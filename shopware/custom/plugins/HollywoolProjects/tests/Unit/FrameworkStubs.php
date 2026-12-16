<?php declare(strict_types=1);

// Minimal stand-ins for the three framework classes ProjectStore touches, so the store runs in
// a bare `php` with a recording fake connection. Nothing here talks to a database.
namespace Doctrine\DBAL {
    enum ArrayParameterType: int
    {
        case BINARY = 1;
    }

    /** Records every statement; reads answer from queues the test fills in order. */
    class Connection
    {
        /** @var list<array{0:string,1:array<string,mixed>}> */
        public array $statements = [];
        /** @var list<mixed> */
        public array $assoc = [];
        /** @var list<mixed> */
        public array $one = [];
        /** @var list<array{0:string,1:array<string,mixed>}> */
        public array $reads = [];

        /** @var ?array<string,mixed> Stateful project row: reads return it, copy writes change it. */
        public ?array $row = null;
        /** @var ?\Closure A second writer that gets in between a read and the write that follows it. */
        public ?\Closure $interleave = null;
        public bool $inTransaction = false;
        /** @var list<list<mixed>> */
        public array $columns = [];

        /** @return mixed */
        public function transactional(\Closure $callback)
        {
            $this->statements[] = ['BEGIN', []];
            $this->inTransaction = true;
            try {
                $result = $callback($this);
            } finally {
                $this->inTransaction = false;
            }
            $this->statements[] = ['COMMIT', []];
            // A writer that was waiting on the row lock gets in only after the commit.
            if ($this->interleave !== null && $this->deferred) {
                $this->deferred = false;
                $run = $this->interleave;
                $this->interleave = null;
                $run();
            }

            return $result;
        }

        private bool $deferred = false;

        public function executeStatement(string $sql, array $params = [], array $types = []): int
        {
            $this->statements[] = [$sql, $params];
            if ($this->row !== null) {
                if (str_contains($sql, '`published_revision` = :r')) {
                    $this->row['published_revision'] = $params['r'];
                }
                if (str_contains($sql, '`pending_revision` = :r')) {
                    $this->row['pending_revision'] = $params['r'];
                }
            }

            return 1;
        }

        public function insert(string $table, array $data): int
        {
            $this->statements[] = ['INSERT ' . $table, $data];

            return 1;
        }

        public function fetchAssociative(string $sql, array $params = [], array $types = []): array|false
        {
            $this->reads[] = [$sql, $params];
            if ($this->row !== null) {
                $result = $this->row;
                if ($this->interleave !== null) {
                    if ($this->inTransaction && str_contains($sql, 'FOR UPDATE')) {
                        $this->deferred = true; // the lock holds the other writer back
                    } else {
                        $run = $this->interleave;
                        $this->interleave = null;
                        $run(); // no lock: the other writer runs right here, between read and write
                    }
                }

                return $result;
            }

            return array_shift($this->assoc) ?? false;
        }

        public function fetchOne(string $sql, array $params = [], array $types = []): mixed
        {
            $this->reads[] = [$sql, $params];

            return array_shift($this->one) ?? false;
        }

        public function fetchAllAssociative(string $sql, array $params = [], array $types = []): array
        {
            $this->reads[] = [$sql, $params];

            return [];
        }

        public function fetchFirstColumn(string $sql, array $params = [], array $types = []): array
        {
            $this->reads[] = [$sql, $params];

            return array_shift($this->columns) ?? [];
        }
    }
}

namespace Shopware\Core {
    final class Defaults
    {
        public const STORAGE_DATE_TIME_FORMAT = 'Y-m-d H:i:s.v';
        public const LIVE_VERSION = '0fa91ce3e96a4bc2be4bd9ce752c3425';
    }
}

namespace Shopware\Core\Framework\Uuid {
    final class Uuid
    {
        public static function isValid(string $id): bool
        {
            return preg_match('/^[0-9a-f]{32}$/', $id) === 1;
        }

        public static function fromHexToBytes(string $hex): string
        {
            return (string) hex2bin($hex);
        }

        public static function fromBytesToHex(string $bytes): string
        {
            return bin2hex($bytes);
        }

        public static function randomHex(): string
        {
            return bin2hex(random_bytes(16));
        }
    }
}
