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

        /** How many joined reads have run. */
        public static int $joins = 0;

        private string|array $_table = '';
        private array $_join = [];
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

        /** Only the join the plugin makes: `{alias}.id = s.element_id`. */
        public function innerJoin($table, $on): static
        {
            $this->_join += $table;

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

            $source = self::$tables[is_array($this->_table) ? reset($this->_table) : $this->_table] ?? [];

            if ($this->_join !== []) {
                self::$joins++;

                return $this->_joined($source);
            }

            $rows = array_values(array_filter(
                $source,
                function (array $row): bool {
                    foreach ($this->_less as $column => $value) {
                        if (!($row[$column] < $value)) {
                            return false;
                        }
                    }

                    foreach ($this->_where as $column => $value) {
                        if (is_array($value) ? !in_array($row[$column] ?? null, $value) : ($row[$column] ?? null) != $value) {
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

        /** Inner joins, with conditions and aliases naming `alias.column`. */
        private function _joined(array $source): array
        {
            $rows = [];

            foreach ($source as $row) {
                $named = $row;

                foreach ($row as $column => $value) {
                    $named["s.{$column}"] = $value;
                }

                foreach ($this->_join as $alias => $table) {
                    $other = array_column(self::$tables[$table] ?? [], null, 'id')[$row['element_id']] ?? null;

                    if ($other === null) {
                        continue 2;
                    }

                    foreach ($other as $column => $value) {
                        $named["{$alias}.{$column}"] = $value;
                    }
                }

                foreach ($this->_where as $column => $value) {
                    if (($named[$column] ?? null) != $value) {
                        continue 2;
                    }
                }

                foreach ($this->_select as $alias => $column) {
                    if (is_string($alias)) {
                        $row[$alias] = $named[$column];
                    }
                }

                $rows[] = in_array('s.*', $this->_select, true)
                    ? $row
                    : array_intersect_key($row, array_flip(array_map(fn (string $c) => substr($c, 2), $this->_select)));
            }

            return $rows;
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

        /** @var object[] nested entries, as `find()->type()` returns them */
        public static array $blocks = [];

        /** How many times the nested entries were read; a read throws when set. */
        public static int $blockReads = 0;
        public static bool $blockReadFails = false;

        /** How many times entries were read by a list of ids; a read throws when set. */
        public static int $titleReads = 0;
        public static bool $titleReadFails = false;

        public string $title = '';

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
        private ?array $_ids = null;
        private ?string $_section = null;
        private ?string $_slug = null;
        private ?string $_type = null;

        public function type($type): static
        {
            $this->_type = $type;

            return $this;
        }

        public function site($site): static
        {
            return $this;
        }

        public function unique(): static
        {
            return $this;
        }

        /** The stored entries named by a list of ids. */
        private function _named(): array
        {
            return array_values(array_filter(Entry::$store, fn ($entry) => in_array($entry->id, $this->_ids, true)));
        }

        public function ids(): array
        {
            return array_map(fn ($entry) => $entry->id, $this->_named());
        }

        public function all(): array
        {
            if ($this->_ids !== null) {
                if (Entry::$titleReadFails) {
                    throw new \RuntimeException('Cannot read titles');
                }

                Entry::$titleReads++;

                return $this->_named();
            }

            if (Entry::$blockReadFails) {
                throw new \RuntimeException('Cannot read entries');
            }

            Entry::$blockReads++;

            return array_values(array_filter(Entry::$blocks, fn ($block) => $block->type === $this->_type));
        }

        public function id($id): static
        {
            if (is_array($id)) {
                $this->_ids = array_map('intval', $id);
            } else {
                $this->_id = (int)$id;
            }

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
        public function __construct(array $config = [])
        {
            foreach ($config as $name => $value) {
                $this->$name = $value;
            }
        }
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
