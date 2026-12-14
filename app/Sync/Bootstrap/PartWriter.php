<?php

namespace App\Sync\Bootstrap;

use RuntimeException;

/**
 * Writes one table's rows for a vessel package as gzipped JSON lines,
 * starting a new part every VesselPackage::ROWS_PER_PART rows, so a large
 * table (the catalogue) never sits in memory as a whole.
 */
class PartWriter
{
    /** @var resource|null */
    private $handle = null;

    private int $part = 0;

    private int $rowsInPart = 0;

    private int $rows = 0;

    /** @var list<array{name: string, file: string, rows: int}> */
    private array $parts = [];

    public function __construct(private string $directory, private string $table)
    {
    }

    public function write(array $row): void
    {
        if ($this->handle === null || $this->rowsInPart >= VesselPackage::ROWS_PER_PART) {
            $this->finishPart();
            $this->part++;
            $file = sprintf('%s.%04d.jsonl.gz', $this->table, $this->part);
            $handle = gzopen($this->directory.'/'.$file, 'wb6');
            if ($handle === false) {
                throw new RuntimeException("Cannot write {$file}.");
            }
            $this->handle = $handle;
            $this->parts[] = ['name' => VesselPackage::partName($this->table, $this->part), 'file' => $file, 'rows' => 0];
        }
        gzwrite($this->handle, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        $this->rowsInPart++;
        $this->rows++;
        $this->parts[array_key_last($this->parts)]['rows']++;
    }

    public function rows(): int
    {
        return $this->rows;
    }

    /** @return list<array{name: string, file: string, rows: int}> */
    public function close(): array
    {
        $this->finishPart();

        return $this->parts;
    }

    private function finishPart(): void
    {
        if ($this->handle !== null) {
            gzclose($this->handle);
            $this->handle = null;
        }
        $this->rowsInPart = 0;
    }
}
