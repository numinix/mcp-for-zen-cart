<?php
declare(strict_types=1);

namespace ZenCartMcp\Services;

/**
 * DB-backed store topic content with revision history.
 * PHP files under includes/zen_cart_mcp/topics/ remain seed/fallback only.
 *
 * PHP 7.4-safe (admin may run older PHP than the MCP endpoint).
 */
final class TopicStoreService
{
    public static function tableTopics(): string
    {
        if (defined('TABLE_ZEN_CART_MCP_TOPICS')) {
            return TABLE_ZEN_CART_MCP_TOPICS;
        }
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        return $prefix . 'zen_cart_mcp_topics';
    }

    public static function tableRevisions(): string
    {
        if (defined('TABLE_ZEN_CART_MCP_TOPIC_REVISIONS')) {
            return TABLE_ZEN_CART_MCP_TOPIC_REVISIONS;
        }
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        return $prefix . 'zen_cart_mcp_topic_revisions';
    }

    public function ensureTables(): bool
    {
        global $db;
        if (!isset($db) || !is_object($db)) {
            return false;
        }
        $topics = self::tableTopics();
        $revs = self::tableRevisions();
        $db->Execute(
            'CREATE TABLE IF NOT EXISTS `' . str_replace('`', '``', $topics) . '` (
                `topic_id` VARCHAR(64) NOT NULL,
                `title` VARCHAR(255) NOT NULL DEFAULT \'\',
                `summary` TEXT NOT NULL,
                `customer_guidance` TEXT NOT NULL,
                `markdown` MEDIUMTEXT NOT NULL,
                `process_json` MEDIUMTEXT NULL,
                `status` VARCHAR(16) NOT NULL DEFAULT \'active\',
                `updated_at` DATETIME NOT NULL,
                `updated_by` INT UNSIGNED NOT NULL DEFAULT 0,
                PRIMARY KEY (`topic_id`),
                KEY `idx_mcp_topics_status` (`status`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $db->Execute(
            'CREATE TABLE IF NOT EXISTS `' . str_replace('`', '``', $revs) . '` (
                `revision_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                `topic_id` VARCHAR(64) NOT NULL,
                `payload_json` MEDIUMTEXT NOT NULL,
                `admin_id` INT UNSIGNED NOT NULL DEFAULT 0,
                `note` VARCHAR(255) NOT NULL DEFAULT \'\',
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`revision_id`),
                KEY `idx_mcp_topic_revs` (`topic_id`, `revision_id`)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        return true;
    }

    /**
     * @return list<array{id: string, title: string, summary: string, status: string, updated_at: string}>
     */
    public function listTopics(bool $includeDeleted = false): array
    {
        global $db;
        if (!isset($db) || !is_object($db) || !$this->ensureTables()) {
            return [];
        }
        $sql = 'SELECT topic_id, title, summary, status, updated_at FROM ' . self::tableTopics();
        if (!$includeDeleted) {
            $sql .= " WHERE status = 'active'";
        }
        $sql .= ' ORDER BY topic_id ASC';
        $result = $db->Execute($sql);
        $out = [];
        while (!$result->EOF) {
            $out[] = [
                'id' => (string) $result->fields['topic_id'],
                'title' => (string) $result->fields['title'],
                'summary' => (string) $result->fields['summary'],
                'status' => (string) $result->fields['status'],
                'updated_at' => (string) $result->fields['updated_at'],
            ];
            $result->MoveNext();
        }
        return $out;
    }

    /**
     * @return array{ok: bool, topic_id: string, title: string, summary: string, process: array, customer_guidance: string, markdown: string, status?: string}|null
     */
    public function getTopic(string $topicId): ?array
    {
        global $db;
        $topicId = $this->normalizeId($topicId);
        if ($topicId === '' || !isset($db) || !is_object($db) || !$this->ensureTables()) {
            return null;
        }
        $result = $db->Execute(
            'SELECT * FROM ' . self::tableTopics() . "
              WHERE topic_id = '" . $db->prepareInput($topicId) . "'
                AND status = 'active'
              LIMIT 1"
        );
        if ($result->EOF) {
            return null;
        }
        return $this->rowToTopic($result->fields);
    }

    /**
     * @param array{title?: string, summary?: string, customer_guidance?: string, markdown?: string, process?: array|string, status?: string} $data
     * @return array{ok: bool, topic_id: string, revision_id?: int, error?: string}
     */
    public function saveTopic(string $topicId, array $data, int $adminId = 0, string $note = ''): array
    {
        global $db;
        $topicId = $this->normalizeId($topicId);
        if ($topicId === '') {
            return ['ok' => false, 'topic_id' => '', 'error' => 'invalid_topic_id'];
        }
        if (!isset($db) || !is_object($db) || !$this->ensureTables()) {
            return ['ok' => false, 'topic_id' => $topicId, 'error' => 'db_unavailable'];
        }

        $title = trim((string) ($data['title'] ?? $topicId));
        $summary = (string) ($data['summary'] ?? '');
        $guidance = (string) ($data['customer_guidance'] ?? '');
        $markdown = (string) ($data['markdown'] ?? '');
        $status = (string) ($data['status'] ?? 'active');
        if (!in_array($status, ['active', 'deleted'], true)) {
            $status = 'active';
        }
        $process = $data['process'] ?? [];
        if (is_string($process)) {
            $decoded = json_decode($process, true);
            $process = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($process)) {
            $process = [];
        }
        $processJson = json_encode($process, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($processJson === false) {
            $processJson = '{}';
        }

        $payload = [
            'id' => $topicId,
            'title' => $title,
            'summary' => $summary,
            'customer_guidance' => $guidance,
            'markdown' => $markdown,
            'process' => $process,
            'status' => $status,
        ];
        $payloadJson = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payloadJson === false) {
            return ['ok' => false, 'topic_id' => $topicId, 'error' => 'json_encode_failed'];
        }

        $exists = $db->Execute(
            'SELECT topic_id FROM ' . self::tableTopics() . "
              WHERE topic_id = '" . $db->prepareInput($topicId) . "' LIMIT 1"
        );
        if ($exists->EOF) {
            $db->Execute(
                'INSERT INTO ' . self::tableTopics() . '
                    (topic_id, title, summary, customer_guidance, markdown, process_json, status, updated_at, updated_by)
                 VALUES (
                    \'' . $db->prepareInput($topicId) . '\',
                    \'' . $db->prepareInput($title) . '\',
                    \'' . $db->prepareInput($summary) . '\',
                    \'' . $db->prepareInput($guidance) . '\',
                    \'' . $db->prepareInput($markdown) . '\',
                    \'' . $db->prepareInput($processJson) . '\',
                    \'' . $db->prepareInput($status) . '\',
                    NOW(),
                    ' . (int) $adminId . '
                 )'
            );
        } else {
            $db->Execute(
                'UPDATE ' . self::tableTopics() . '
                    SET title = \'' . $db->prepareInput($title) . '\',
                        summary = \'' . $db->prepareInput($summary) . '\',
                        customer_guidance = \'' . $db->prepareInput($guidance) . '\',
                        markdown = \'' . $db->prepareInput($markdown) . '\',
                        process_json = \'' . $db->prepareInput($processJson) . '\',
                        status = \'' . $db->prepareInput($status) . '\',
                        updated_at = NOW(),
                        updated_by = ' . (int) $adminId . '
                  WHERE topic_id = \'' . $db->prepareInput($topicId) . '\''
            );
        }

        $db->Execute(
            'INSERT INTO ' . self::tableRevisions() . '
                (topic_id, payload_json, admin_id, note, created_at)
             VALUES (
                \'' . $db->prepareInput($topicId) . '\',
                \'' . $db->prepareInput($payloadJson) . '\',
                ' . (int) $adminId . ',
                \'' . $db->prepareInput($note !== '' ? $note : 'save') . '\',
                NOW()
             )'
        );
        $revisionId = (int) $db->Insert_ID();

        return ['ok' => true, 'topic_id' => $topicId, 'revision_id' => $revisionId];
    }

    /** @return array{ok: bool, topic_id: string, error?: string} */
    public function softDelete(string $topicId, int $adminId = 0): array
    {
        $current = $this->getTopic($topicId);
        if ($current === null) {
            // May already be deleted — load raw
            global $db;
            $topicId = $this->normalizeId($topicId);
            if ($topicId === '' || !isset($db) || !is_object($db)) {
                return ['ok' => false, 'topic_id' => $topicId, 'error' => 'not_found'];
            }
            $row = $db->Execute(
                'SELECT * FROM ' . self::tableTopics() . "
                  WHERE topic_id = '" . $db->prepareInput($topicId) . "' LIMIT 1"
            );
            if ($row->EOF) {
                return ['ok' => false, 'topic_id' => $topicId, 'error' => 'not_found'];
            }
            $current = $this->rowToTopic($row->fields);
        }
        $current['status'] = 'deleted';
        return $this->saveTopic($topicId, $current, $adminId, 'soft_delete');
    }

    /**
     * @return list<array{revision_id: int, topic_id: string, admin_id: int, note: string, created_at: string}>
     */
    public function listRevisions(string $topicId, int $limit = 50): array
    {
        global $db;
        $topicId = $this->normalizeId($topicId);
        if ($topicId === '' || !isset($db) || !is_object($db) || !$this->ensureTables()) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        $result = $db->Execute(
            'SELECT revision_id, topic_id, admin_id, note, created_at FROM ' . self::tableRevisions() . "
              WHERE topic_id = '" . $db->prepareInput($topicId) . "'
              ORDER BY revision_id DESC
              LIMIT " . (int) $limit
        );
        $out = [];
        while (!$result->EOF) {
            $out[] = [
                'revision_id' => (int) $result->fields['revision_id'],
                'topic_id' => (string) $result->fields['topic_id'],
                'admin_id' => (int) $result->fields['admin_id'],
                'note' => (string) $result->fields['note'],
                'created_at' => (string) $result->fields['created_at'],
            ];
            $result->MoveNext();
        }
        return $out;
    }

    /** @return array{ok: bool, topic_id: string, error?: string} */
    public function restoreRevision(int $revisionId, int $adminId = 0): array
    {
        global $db;
        if ($revisionId < 1 || !isset($db) || !is_object($db) || !$this->ensureTables()) {
            return ['ok' => false, 'topic_id' => '', 'error' => 'invalid_revision'];
        }
        $row = $db->Execute(
            'SELECT * FROM ' . self::tableRevisions() . ' WHERE revision_id = ' . (int) $revisionId . ' LIMIT 1'
        );
        if ($row->EOF) {
            return ['ok' => false, 'topic_id' => '', 'error' => 'revision_not_found'];
        }
        $payload = json_decode((string) $row->fields['payload_json'], true);
        if (!is_array($payload)) {
            return ['ok' => false, 'topic_id' => (string) $row->fields['topic_id'], 'error' => 'bad_payload'];
        }
        $topicId = (string) ($payload['id'] ?? $row->fields['topic_id']);
        return $this->saveTopic($topicId, $payload, $adminId, 'restore_revision_' . $revisionId);
    }

    /**
     * Seed active topics from PHP files when DB row missing (idempotent).
     * The legacy includes/numinix_mcp/topics directory is read as a fallback
     * for upgraded stores; the zen_cart_mcp path wins when both define an id.
     * @return array{seeded: int, skipped: int, errors: list<string>}
     */
    public function seedFromPhpFiles(int $adminId = 0): array
    {
        $seeded = 0;
        $skipped = 0;
        $errors = [];
        $files = [];
        foreach ($this->storeTopicsDirs() as $dir) {
            foreach (glob($dir . '/*.php') ?: [] as $file) {
                $id = basename($file, '.php');
                if (!isset($files[$id])) {
                    $files[$id] = $file;
                }
            }
        }
        if ($files === []) {
            return ['seeded' => 0, 'skipped' => 0, 'errors' => ['topics_dir_missing']];
        }
        ksort($files);
        foreach ($files as $id => $file) {
            $id = (string) $id;
            if ($this->normalizeId($id) === '') {
                continue;
            }
            if ($this->getTopic($id) !== null) {
                $skipped++;
                continue;
            }
            $data = $this->includeTopicFile($file);
            if ($data === null) {
                $errors[] = $id . ': invalid_php';
                continue;
            }
            $result = $this->saveTopic($id, [
                'title' => (string) ($data['title'] ?? $id),
                'summary' => (string) ($data['summary'] ?? ''),
                'customer_guidance' => (string) ($data['customer_guidance'] ?? ''),
                'markdown' => (string) ($data['markdown'] ?? ''),
                'process' => $data['process'] ?? [],
                'status' => 'active',
            ], $adminId, 'seed_from_php');
            if (!empty($result['ok'])) {
                $seeded++;
            } else {
                $errors[] = $id . ': ' . ($result['error'] ?? 'save_failed');
            }
        }
        return ['seeded' => $seeded, 'skipped' => $skipped, 'errors' => $errors];
    }

    /** @return array{topics: list<array<string, mixed>>} */
    public function exportJson(bool $includeDeleted = false): array
    {
        global $db;
        $list = $this->listTopics($includeDeleted);
        $topics = [];
        foreach ($list as $meta) {
            $full = null;
            if (isset($db) && is_object($db)) {
                $row = $db->Execute(
                    'SELECT * FROM ' . self::tableTopics() . "
                      WHERE topic_id = '" . $db->prepareInput($meta['id']) . "' LIMIT 1"
                );
                if (!$row->EOF) {
                    $full = $this->rowToTopic($row->fields);
                }
            }
            if ($full !== null) {
                $topics[] = $full;
            }
        }
        return ['topics' => $topics, 'exported_at' => date('c')];
    }

    /**
     * @param array{topics?: list<array<string, mixed>>}|list<array<string, mixed>> $payload
     * @return array{imported: int, errors: list<string>}
     */
    public function importJson($payload, int $adminId = 0): array
    {
        $topics = [];
        if (isset($payload['topics']) && is_array($payload['topics'])) {
            $topics = $payload['topics'];
        } elseif (is_array($payload) && isset($payload[0]) && is_array($payload[0])) {
            $topics = $payload;
        }
        $imported = 0;
        $errors = [];
        foreach ($topics as $topic) {
            if (!is_array($topic)) {
                continue;
            }
            $id = (string) ($topic['topic_id'] ?? $topic['id'] ?? '');
            $result = $this->saveTopic($id, $topic, $adminId, 'import_json');
            if (!empty($result['ok'])) {
                $imported++;
            } else {
                $errors[] = $id . ': ' . ($result['error'] ?? 'failed');
            }
        }
        return ['imported' => $imported, 'errors' => $errors];
    }

    /**
     * Load a PHP topic file for fallback (no DB).
     * @return array<string, mixed>|null
     */
    public function loadPhpTopic(string $topicId): ?array
    {
        $topicId = $this->normalizeId($topicId);
        if ($topicId === '') {
            return null;
        }
        foreach ($this->storeTopicsDirs() as $dir) {
            $file = $dir . '/' . $topicId . '.php';
            if (is_file($file)) {
                return $this->includeTopicFile($file);
            }
        }
        return null;
    }

    /**
     * @return list<array{id: string, title: string, summary: string}>
     */
    public function listPhpTopicMeta(): array
    {
        $files = [];
        foreach ($this->storeTopicsDirs() as $dir) {
            foreach (glob($dir . '/*.php') ?: [] as $file) {
                $id = basename($file, '.php');
                if (!isset($files[$id])) {
                    $files[$id] = $file;
                }
            }
        }
        if ($files === []) {
            return [];
        }
        ksort($files);
        $out = [];
        foreach ($files as $id => $file) {
            $id = (string) $id;
            if ($this->normalizeId($id) === '') {
                continue;
            }
            if (in_array($id, ['order-cancel', 'order-address-change', 'shipping-upgrade'], true)) {
                continue;
            }
            $data = $this->includeTopicFile($file);
            if ($data === null) {
                continue;
            }
            $out[] = [
                'id' => (string) ($data['id'] ?? $id),
                'title' => (string) ($data['title'] ?? $id),
                'summary' => (string) ($data['summary'] ?? ($data['customer_guidance'] ?? '')),
            ];
        }
        return $out;
    }

    public function storeTopicsDir(): string
    {
        if (!defined('DIR_FS_CATALOG') || DIR_FS_CATALOG === '') {
            return '';
        }
        return rtrim((string) DIR_FS_CATALOG, '/\\') . '/includes/zen_cart_mcp/topics';
    }

    /** New directory first, then the Numinix MCP 1.x compatibility directory. */
    public function storeTopicsDirs(): array
    {
        $primary = $this->storeTopicsDir();
        if ($primary === '') {
            return [];
        }
        $legacy = preg_replace('/zen_cart_mcp\/topics$/', 'numinix_mcp/topics', $primary);
        $dirs = [$primary];
        if (is_string($legacy) && $legacy !== $primary && is_dir($legacy)) {
            $dirs[] = $legacy;
        }
        return array_values(array_filter($dirs, 'is_dir'));
    }

    private function normalizeId(string $topicId): string
    {
        $topicId = trim($topicId);
        if ($topicId === '' || !preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $topicId)) {
            return '';
        }
        return $topicId;
    }

    /** @return array<string, mixed>|null */
    private function includeTopicFile(string $file): ?array
    {
        try {
            /** @var mixed $data */
            $data = include $file;
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{ok: bool, topic_id: string, title: string, summary: string, process: array, customer_guidance: string, markdown: string, status: string}
     */
    private function rowToTopic(array $fields): array
    {
        $process = [];
        if (!empty($fields['process_json'])) {
            $decoded = json_decode((string) $fields['process_json'], true);
            if (is_array($decoded)) {
                $process = $decoded;
            }
        }
        $title = (string) ($fields['title'] ?? '');
        $guidance = (string) ($fields['customer_guidance'] ?? '');
        $markdown = (string) ($fields['markdown'] ?? '');
        if ($markdown === '' && $guidance !== '') {
            $markdown = '# ' . $title . "\n\n" . $guidance . "\n";
        }
        return [
            'ok' => true,
            'topic_id' => (string) ($fields['topic_id'] ?? ''),
            'title' => $title,
            'summary' => (string) ($fields['summary'] ?? ''),
            'process' => $process,
            'customer_guidance' => $guidance,
            'markdown' => $markdown,
            'status' => (string) ($fields['status'] ?? 'active'),
        ];
    }
}
