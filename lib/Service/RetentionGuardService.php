<?php

declare(strict_types=1);

namespace OCA\RetentionGuard\Service;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\SystemTag\ISystemTag;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;
use Symfony\Component\Console\Output\OutputInterface;

class RetentionGuardService {
	private const OBJECT_TYPE_FILES = 'files';
	private const TAG_PROTECTED = 'protected';
	private const TAG_LAST_USED = 'last_used';
	private const BATCH_SIZE = 500;

	/** @var array<int, int|null> */
	private array $parentCache = [];

	public function __construct(
		private ISystemTagManager $systemTagManager,
		private ISystemTagObjectMapper $systemTagObjectMapper,
		private IDBConnection $db,
		private IConfig $config,
	) {
	}

	/**
	 * @return array{protectedRoots:int, checkedNodes:int, removedTags:int, errors:int, limitReached:bool}
	 */
	public function cleanup(bool $dryRun, ?string $path, int $limit, OutputInterface $output): array {
		$this->parentCache = [];

		$result = [
			'protectedRoots' => 0,
			'checkedNodes' => 0,
			'removedTags' => 0,
			'errors' => 0,
			'limitReached' => false,
		];

		$protectedTagIds = $this->findTagIdsByName(self::TAG_PROTECTED);
		if ($protectedTagIds === []) {
			$output->writeln('<comment>System tag "protected" wurde nicht gefunden.</comment>', OutputInterface::VERBOSITY_VERBOSE);
			return $result;
		}

		$lastUsedTagIds = $this->findTagIdsByName(self::TAG_LAST_USED);
		if ($lastUsedTagIds === []) {
			$output->writeln('<comment>System tag "last_used" wurde nicht gefunden.</comment>', OutputInterface::VERBOSITY_VERBOSE);
			return $result;
		}

		$protectedRoots = $this->getProtectedRootIds($protectedTagIds);
		$startIds = $this->resolveStartIds($protectedRoots, $path, $output, $result);
		$result['protectedRoots'] = count($startIds);

		if ($startIds === []) {
			return $result;
		}

		$this->scanAndCleanup($startIds, $lastUsedTagIds, $dryRun, $limit, $output, $result);

		return $result;
	}

	/**
	 * @return list<string>
	 */
	private function findTagIdsByName(string $name): array {
		return array_values(array_map(
			static fn (ISystemTag $tag): string => $tag->getId(),
			array_filter(
				$this->systemTagManager->getAllTags(null, $name),
				static fn (ISystemTag $tag): bool => $tag->getName() === $name,
			),
		));
	}

	/**
	 * @param list<string> $protectedTagIds
	 * @return int[]
	 */
	private function getProtectedRootIds(array $protectedTagIds): array {
		$ids = [];
		foreach ($protectedTagIds as $tagId) {
			$offset = '';
			do {
				$chunk = $this->systemTagObjectMapper->getObjectIdsForTags($tagId, self::OBJECT_TYPE_FILES, self::BATCH_SIZE, $offset);
				foreach ($chunk as $objectId) {
					$id = (int)$objectId;
					$ids[$id] = $id;
					$offset = (string)$objectId;
				}
			} while (count($chunk) === self::BATCH_SIZE);
		}

		return array_values($ids);
	}

	/**
	 * @param int[] $protectedRoots
	 * @param array{protectedRoots:int, checkedNodes:int, removedTags:int, errors:int, limitReached:bool} $result
	 * @return int[]
	 */
	private function resolveStartIds(array $protectedRoots, ?string $path, OutputInterface $output, array &$result): array {
		if ($path === null || trim($path) === '' || trim($path) === '/') {
			return $this->filterExistingIds($protectedRoots, $output, $result);
		}

		$scopeIds = $this->findFileIdsByPath($path);
		if ($scopeIds === []) {
			$output->writeln('<error>Keine Datei/kein Ordner fuer --path gefunden: ' . $path . '</error>');
			$result['errors']++;
			return [];
		}

		$startIds = [];
		foreach ($protectedRoots as $protectedRoot) {
			foreach ($scopeIds as $scopeId) {
				if ($this->isSameOrDescendant($protectedRoot, $scopeId)) {
					$startIds[$protectedRoot] = $protectedRoot;
				} elseif ($this->isSameOrDescendant($scopeId, $protectedRoot)) {
					$startIds[$scopeId] = $scopeId;
				}
			}
		}

		return $this->filterExistingIds(array_values($startIds), $output, $result);
	}

	/**
	 * @param int[] $ids
	 * @param array{protectedRoots:int, checkedNodes:int, removedTags:int, errors:int, limitReached:bool} $result
	 * @return int[]
	 */
	private function filterExistingIds(array $ids, OutputInterface $output, array &$result): array {
		$rows = $this->getFileCacheRows($ids);
		$existing = [];
		foreach ($ids as $id) {
			if (isset($rows[$id])) {
				$existing[$id] = $id;
				continue;
			}

			$output->writeln('<error>Fileid nicht in filecache gefunden: ' . $id . '</error>', OutputInterface::VERBOSITY_VERBOSE);
			$result['errors']++;
		}

		return array_values($existing);
	}

	/**
	 * @param int[] $startIds
	 * @param list<string> $lastUsedTagIds
	 * @param array{protectedRoots:int, checkedNodes:int, removedTags:int, errors:int, limitReached:bool} $result
	 */
	private function scanAndCleanup(array $startIds, array $lastUsedTagIds, bool $dryRun, int $limit, OutputInterface $output, array &$result): void {
		$queue = array_values(array_unique($startIds));
		$visited = [];

		while ($queue !== []) {
			$current = [];
			while ($queue !== [] && count($current) < self::BATCH_SIZE) {
				$id = (int)array_shift($queue);
				if (isset($visited[$id])) {
					continue;
				}
				$visited[$id] = true;
				$current[] = $id;
			}

			if ($current === []) {
				continue;
			}

			$result['checkedNodes'] += count($current);
			$rows = $this->getFileCacheRows($current);
			$tagMapping = $this->systemTagObjectMapper->getTagIdsForObjects(array_map('strval', $current), self::OBJECT_TYPE_FILES);

			foreach ($current as $fileId) {
				$assignedTags = $tagMapping[(string)$fileId] ?? [];
				$removeTagIds = array_values(array_intersect($assignedTags, $lastUsedTagIds));
				if ($removeTagIds === []) {
					continue;
				}

				try {
					if (!$dryRun) {
						$this->systemTagObjectMapper->unassignTags((string)$fileId, self::OBJECT_TYPE_FILES, $removeTagIds);
						$this->writeLog('info', 'Removed last_used tag from protected content', [
							'fileId' => $fileId,
							'path' => $rows[$fileId]['path'] ?? null,
						]);
					}

					$result['removedTags']++;
					$output->writeln(
						($dryRun ? '[dry-run] last_used wuerde entfernt: ' : 'last_used entfernt: ') . 'fileid=' . $fileId . ' path=' . ($rows[$fileId]['path'] ?? '<unknown>'),
						OutputInterface::VERBOSITY_VERBOSE,
					);

					if ($limit > 0 && $result['removedTags'] >= $limit) {
						$result['limitReached'] = true;
						return;
					}
				} catch (\Throwable $e) {
					$result['errors']++;
					$this->writeLog('error', 'Failed to remove last_used tag from protected content', [
						'fileId' => $fileId,
						'exception' => $e->getMessage(),
					]);
					$output->writeln('<error>Fehler bei fileid=' . $fileId . ': ' . $e->getMessage() . '</error>', OutputInterface::VERBOSITY_VERBOSE);
				}
			}

			foreach ($this->getChildIds($current) as $childId) {
				if (!isset($visited[$childId])) {
					$queue[] = $childId;
				}
			}
		}
	}

	/**
	 * @return int[]
	 */
	private function findFileIdsByPath(string $path): array {
		$normalized = trim($path, '/');
		if ($normalized === '') {
			return [];
		}

		$candidates = array_values(array_unique([
			$normalized,
			'files/' . $normalized,
		]));

		$query = $this->db->getQueryBuilder();
		$query->select('fileid')
			->from('filecache')
			->where($query->expr()->in('path', $query->createNamedParameter($candidates, IQueryBuilder::PARAM_STR_ARRAY)))
			->orWhere($query->expr()->like('path', $query->createNamedParameter('%/' . $this->db->escapeLikeParameter($normalized))));

		$result = $query->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			$ids[] = (int)$row['fileid'];
		}
		$result->closeCursor();

		return array_values(array_unique($ids));
	}

	private function isSameOrDescendant(int $fileId, int $ancestorId): bool {
		$current = $fileId;
		$seen = [];
		while ($current > 0 && !isset($seen[$current])) {
			if ($current === $ancestorId) {
				return true;
			}
			$seen[$current] = true;
			$parent = $this->getParentId($current);
			if ($parent === null || $parent === $current) {
				return false;
			}
			$current = $parent;
		}

		return false;
	}

	private function getParentId(int $fileId): ?int {
		if (array_key_exists($fileId, $this->parentCache)) {
			return $this->parentCache[$fileId];
		}

		$query = $this->db->getQueryBuilder();
		$query->select('parent')
			->from('filecache')
			->where($query->expr()->eq('fileid', $query->createNamedParameter($fileId, IQueryBuilder::PARAM_INT)));

		$result = $query->executeQuery();
		$parent = $result->fetchOne();
		$result->closeCursor();

		$this->parentCache[$fileId] = $parent === false || $parent === null ? null : (int)$parent;
		return $this->parentCache[$fileId];
	}

	/**
	 * @param int[] $parentIds
	 * @return int[]
	 */
	private function getChildIds(array $parentIds): array {
		if ($parentIds === []) {
			return [];
		}

		$query = $this->db->getQueryBuilder();
		$query->select('fileid')
			->from('filecache')
			->where($query->expr()->in('parent', $query->createNamedParameter($parentIds, IQueryBuilder::PARAM_INT_ARRAY)));

		$result = $query->executeQuery();
		$ids = [];
		while ($row = $result->fetch()) {
			$ids[] = (int)$row['fileid'];
		}
		$result->closeCursor();

		return $ids;
	}

	/**
	 * @param int[] $fileIds
	 * @return array<int, array{fileid:int, parent:int, path:string, name:string}>
	 */
	private function getFileCacheRows(array $fileIds): array {
		if ($fileIds === []) {
			return [];
		}

		$query = $this->db->getQueryBuilder();
		$query->select('fileid', 'parent', 'path', 'name')
			->from('filecache')
			->where($query->expr()->in('fileid', $query->createNamedParameter($fileIds, IQueryBuilder::PARAM_INT_ARRAY)));

		$result = $query->executeQuery();
		$rows = [];
		while ($row = $result->fetch()) {
			$rows[(int)$row['fileid']] = [
				'fileid' => (int)$row['fileid'],
				'parent' => (int)$row['parent'],
				'path' => (string)$row['path'],
				'name' => (string)$row['name'],
			];
		}
		$result->closeCursor();

		return $rows;
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private function writeLog(string $level, string $message, array $context = []): void {
		$dataDirectory = $this->config->getSystemValueString('datadirectory', '');
		if ($dataDirectory === '') {
			return;
		}

		$line = json_encode([
			'time' => date('c'),
			'level' => $level,
			'app' => 'retention_guard',
			'message' => $message,
			'context' => $context,
		], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

		if ($line === false) {
			return;
		}

		@file_put_contents(
			rtrim($dataDirectory, '/\\') . '/retention_guard.log',
			$line . PHP_EOL,
			FILE_APPEND | LOCK_EX,
		);
	}
}
