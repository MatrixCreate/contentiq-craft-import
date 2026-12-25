<?php

/**
 * In-memory assets, volumes and folders, just enough for
 * ImageImportService::_importAsset() and AssetRekeyService to run their REAL
 * code in the standalone runner: the key lookup, the move decision and the
 * filename fallback. Downloads are not covered — a test URL is refused by the
 * public-host guard before anything is fetched. Only ever loaded by
 * tests/run-transforms.php.
 *
 * @author Matrix Create <hello@matrixcreate.com>
 * @since 1.48.0
 */

namespace craft\models {
    class Volume
    {
        public function __construct(public int $id = 1)
        {
        }

        public function getFs(): object
        {
            return new class {
                public function fileExists(string $path): bool
                {
                    return false;
                }
            };
        }

        public function fileExists(string $path): bool
        {
            return true;
        }
    }

    class VolumeFolder
    {
        public string $path = '';

        public function __construct(public int $id = 0, public int $volumeId = 1)
        {
        }
    }
}

namespace craft\elements {
    class Asset
    {
        public const SCENARIO_CREATE = 'create';

        /** @var array<int, Asset> live assets by id */
        public static array $store = [];

        public int $id = 0;
        public int $volumeId = 1;
        public int $folderId = 0;
        public string $filename = '';
        public ?\DateTime $dateCreated = null;
        public bool $avoidFilenameConflicts = false;
        public ?string $tempFilePath = null;
        public ?string $newLocation = null;
        public ?string $title = null;
        public ?string $alt = null;

        public static function make(int $id, string $filename, int $folderId, string $created = '2026-12-25T12:00:00+00:00', int $volumeId = 1): self
        {
            $asset              = new self();
            $asset->id          = $id;
            $asset->filename    = $filename;
            $asset->folderId    = $folderId;
            $asset->volumeId    = $volumeId;
            $asset->dateCreated = new \DateTime($created);

            return self::$store[$id] = $asset;
        }

        public static function find(): AssetQueryStub
        {
            return new AssetQueryStub();
        }

        public function setScenario(string $scenario): void
        {
        }

        public function getFirstErrors(): array
        {
            return [];
        }

        public function getFilename(): string
        {
            return $this->filename;
        }

        public function getPath(): string
        {
            return $this->filename;
        }

        public function getVolume(): \craft\models\Volume
        {
            return new \craft\models\Volume($this->volumeId);
        }
    }

    class AssetQueryStub
    {
        private array $_where = [];

        public function __call(string $name, array $arguments): static
        {
            if (in_array($name, ['id', 'volumeId', 'folderId', 'filename'], true)) {
                $this->_where[$name] = $arguments[0];
            }

            return $this;
        }

        public function one(): ?Asset
        {
            foreach (Asset::$store as $asset) {
                foreach ($this->_where as $property => $value) {
                    if ($asset->$property != $value) {
                        continue 2;
                    }
                }

                return $asset;
            }

            return null;
        }

        public function exists(): bool
        {
            return $this->one() !== null;
        }
    }
}
