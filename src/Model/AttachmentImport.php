<?php
declare(strict_types=1);

namespace Uskur\Attachments\Model;

use Cake\Log\Log;
use InvalidArgumentException;
use LogicException;
use Throwable;
use UnexpectedValueException;
use Uskur\Attachments\Model\Table\AttachmentsTable;

/**
 * One trusted import inside the caller's transaction. Sources are caller-owned temporary files.
 * Each owner must be persisted and authorized by the caller before saving the batch.
 */
final class AttachmentImport
{
    private array $files = [];
    private array $created = [];

    /** Bind storage and persistence to the same plugin table. */
    public function __construct(private AttachmentsTable $table)
    {
    }

    /** Inspect a source once and check for conflicts without creating any stored files. */
    public function registerFile(string $path, string $hash, string $sha256): array
    {
        $target = $this->table->localPath($hash);
        if (!is_file($path) || md5_file($path) !== $hash || hash_file('sha256', $path) !== $sha256) {
            throw new InvalidArgumentException('Attachment source checksum mismatch.');
        }
        if (
            is_link($target) || is_link(dirname($target))
            || (file_exists($target) && (!is_file($target) || hash_file('sha256', $target) !== $sha256))
        ) {
            throw new UnexpectedValueException('Attachment storage conflict.');
        }
        $size = filesize($path);
        $type = mime_content_type($path);
        if ($size === false || $type === false || !$size) {
            throw new InvalidArgumentException('Attachment source could not be inspected.');
        }
        $metadata = ['size' => $size, 'filetype' => $type, 'md5' => $hash];
        $this->files[$hash] = compact('path', 'sha256', 'metadata');

        return $metadata;
    }

    /** Save distinct records in owner and sibling order, even when they share the same bytes. */
    public function save(array $rows): void
    {
        $connection = $this->table->getConnection();
        if (!$connection->inTransaction()) {
            throw new LogicException('Attachment import requires an active transaction.');
        }
        if (!$rows) {
            return;
        }
        $fields = array_flip(['id', 'model', 'foreign_key', 'filename', 'details', 'created', 'sequence']);
        $written = [];
        try {
            usort($rows, static fn($a, $b) => ($a['sequence'] ?? PHP_INT_MAX) <=> ($b['sequence'] ?? PHP_INT_MAX));
            $pending = array_column($rows, null, 'id');
            if (count($pending) !== count($rows)) {
                throw new InvalidArgumentException('Duplicate attachment ID.');
            }
            while ($pending) {
                $count = count($pending);
                foreach ($pending as $id => $row) {
                    if (
                        isset($pending[$row['foreign_key']])
                        && $this->table->getOwnerTable($row['model'])->getTable() === $this->table->getTable()
                    ) {
                        continue;
                    }
                    $hash = $row['md5'];
                    $file = $this->files[$hash] ?? null;
                    if (!$file || !is_string($id) || $id === '') {
                        throw new InvalidArgumentException('Missing attachment source or destination ID.');
                    }
                    $values = array_intersect_key($row, $fields) + $file['metadata'];
                    $entity = $this->table->newEntity($values, [
                        'accessibleFields' => array_fill_keys(array_keys($values), true),
                        'associated' => [],
                    ]);
                    if (!isset($written[$hash])) {
                        $entity->set('tmpPath', $file['path']);
                    }
                    $this->table->saveOrFail($entity, [
                        'checkExisting' => false,
                        'associated' => [],
                        'attachmentImport' => $this,
                        'expectedSha256' => $file['sha256'],
                    ]);
                    $written[$hash] = true;
                    unset($pending[$id]);
                }
                if ($count === count($pending)) {
                    throw new InvalidArgumentException('Circular attachment ownership.');
                }
            }
        } catch (Throwable $e) {
            Log::write('error', 'Attachment import failed.', [
                'attachment_id' => $id ?? null, 'error' => $e::class,
            ]);
            throw $e;
        }
        $total = count($rows);
        $connection->afterCommit(static function () use ($total): void {
            Log::write('info', 'Attachments imported.', ['count' => $total]);
        });
    }

    /** @internal Record a completed create immediately, before any subsequent I/O can fail. */
    public function created(string $hash, string $storage): void
    {
        $this->created[$hash][$storage] = true;
    }

    /** Invoke only after the database transaction has rolled back. */
    public function rollback(): void
    {
        foreach ($this->created as $hash => $stores) {
            $removed = $this->table->removeUnreferencedFile($hash, isset($stores['local']), isset($stores['s3']));
            if ($removed) {
                unset($this->created[$hash]);
                Log::write('info', 'Attachment import rollback processed.', ['md5' => $hash]);
            }
        }
    }
}
