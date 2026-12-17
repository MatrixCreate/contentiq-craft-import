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

        private string $_table = '';
        private array $_where = [];

        public function select($columns = null): static
        {
            return $this;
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
            $this->_where = array_merge($this->_where, $condition);

            return $this;
        }

        public function all(): array
        {
            return array_values(array_filter(
                self::$tables[$this->_table] ?? [],
                function (array $row): bool {
                    foreach ($this->_where as $column => $value) {
                        if (($row[$column] ?? null) != $value) {
                            return false;
                        }
                    }

                    return true;
                },
            ));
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
    }
}

namespace craft\queue {
    abstract class BaseBatchedJob
    {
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
