<?php

/**
 * In-memory stand-ins for the Craft query surface the lookup and lock logic
 * touches: craft\db\Query (rows keyed by table), craft\elements\Entry::find()
 * (an array of fake entries), craft\helpers\Db::escapeParam(), and the
 * queue base classes ImportPagesJob extends. Just enough for
 * ImportService::findExistingEntry(), ::_lookupTestimonialEntry() and
 * ImportPagesJob::_processPage() to run their REAL code in the standalone
 * runner. Not Craft's behaviour beyond equality filters — see craft-stubs.php.
 * Only ever loaded by tests/run-transforms.php.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.46.0
 */

namespace craft\db {
    class Query
    {
        /** @var array<string, array<int, array>> table => rows */
        public static array $tables = [];

        /** @var string[] columns no table has: naming one fails, as a database would */
        public static array $missingColumns = [];

        private string $_table = '';
        private array $_where = [];
        private array $_less = [];
        private array $_select = [];

        public function select($columns = null): static
        {
            $this->_select = (array)$columns;

            return $this;
        }

        public function orderBy($columns): static
        {
            return $this;
        }

        public function column(): array
        {
            return array_column($this->all(), $this->_select[0] ?? 'id');
        }

        public function from($table): static
        {
            $this->_table = $table;

            return $this;
        }

        public function where($condition): static
        {
            $this->_where = $condition;

            return $this;
        }

        public function andWhere($condition): static
        {
            // Only the one operator form the plugin's tested paths use.
            if (($condition[0] ?? null) === '<') {
                $this->_less[$condition[1]] = $condition[2];

                return $this;
            }

            $this->_where = array_merge($this->_where, $condition);

            return $this;
        }

        public function all(): array
        {
            if (array_intersect($this->_select, self::$missingColumns) !== []) {
                throw new \RuntimeException('Unknown column');
            }

            $rows = array_values(array_filter(
                self::$tables[$this->_table] ?? [],
                function (array $row): bool {
                    foreach ($this->_less as $column => $value) {
                        if (!($row[$column] < $value)) {
                            return false;
                        }
                    }

                    foreach ($this->_where as $column => $value) {
                        if (($row[$column] ?? null) != $value) {
                            return false;
                        }
                    }

                    return true;
                },
            ));

            // Only the columns asked for come back.
            return $this->_select === [] || $this->_select === ['*']
                ? $rows
                : array_map(fn (array $row): array => array_intersect_key($row, array_flip($this->_select)), $rows);
        }

        public function one(): ?array
        {
            return $this->all()[0] ?? null;
        }

        public function scalar(): mixed
        {
            $row = $this->one();

            return $row === null ? false : reset($row);
        }

        public function exists(): bool
        {
            return $this->all() !== [];
        }
    }
}

namespace craft\elements {
    class Entry
    {
        /** @var array<int, Entry> live (non-trashed) entries by id */
        public static array $store = [];

        public int $id = 0;
        public string $slug = '';
        public string $sectionHandle = '';

        public static function make(int $id, string $section, string $slug): self
        {
            $entry                = new self();
            $entry->id            = $id;
            $entry->sectionHandle = $section;
            $entry->slug          = $slug;

            return self::$store[$id] = $entry;
        }

        public static function find(): EntryQueryStub
        {
            return new EntryQueryStub();
        }

        public function getSection(): object
        {
            return (object)['handle' => $this->sectionHandle];
        }
    }

    class EntryQueryStub
    {
        private ?int $_id = null;
        private ?string $_section = null;
        private ?string $_slug = null;

        public function id($id): static
        {
            $this->_id = (int)$id;

            return $this;
        }

        public function section($section): static
        {
            $this->_section = $section;

            return $this;
        }

        public function slug($slug): static
        {
            $this->_slug = $slug;

            return $this;
        }

        public function status($status): static
        {
            return $this;
        }

        public function one(): ?Entry
        {
            foreach (Entry::$store as $entry) {
                if (($this->_id === null || $entry->id === $this->_id)
                    && ($this->_section === null || $entry->sectionHandle === $this->_section)
                    && ($this->_slug === null || $entry->slug === $this->_slug)
                ) {
                    return $entry;
                }
            }

            return null;
        }
    }
}

namespace craft\helpers {
    class Db
    {
        public static function escapeParam($value): string
        {
            return (string)$value;
        }

        public static function prepareDateForDb($date): string
        {
            return $date->format('Y-m-d H:i:s');
        }
    }
}

namespace craft\base {
    interface Batchable
    {
    }
}

namespace craft\db {
    class QueryBatcher
    {
    }
}

namespace craft\i18n {
    class Translation
    {
    }
}

namespace craft\helpers {
    class Queue
    {
        /** @var object[] jobs pushed, newest last */
        public static array $pushed = [];

        public static function push($job, $priority = null, $delay = null, $ttr = null): string
        {
            self::$pushed[] = $job;

            return (string)count(self::$pushed);
        }
    }
}

namespace craft\queue {
    abstract class BaseBatchedJob
    {
    }

    abstract class BaseJob
    {
        public function __construct(array $config = [])
        {
            foreach ($config as $name => $value) {
                $this->$name = $value;
            }
        }
    }
}

namespace yii\queue {
    interface RetryableJobInterface
    {
    }

    class PushEvent
    {
    }

    class Queue
    {
    }
}
