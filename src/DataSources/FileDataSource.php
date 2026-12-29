<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 James F. Hogan, Jr.

declare(strict_types=1);

namespace LogicTapcraft\DataSources;

use LogicTapcraft\Exceptions\DataSourceException;
use JsonException;
use RuntimeException;
use stdClass;

/**
 * A data source read from files in one folder: a JSON file, or a CSV (a header row, then one row per
 * record). The pattern names the file from the request's criteria, so a host points a source at a
 * folder with no code: `new FileDataSource('appraisal', '/srv/data/appraisals', 'appraisal-{application}.json')`.
 *
 * With a record key, the file is the whole source: one JSON object of records, each under its key
 * (`{"diego": {...}, "priya": {...}}`), and the answer is the one record the criteria's value names:
 * `new FileDataSource('person', '/srv/data', 'person.json', recordKey: 'foreign_key')`. The source keeps the
 * last file of records it decoded, by the hash of its bytes, so a fetch from a file unchanged since reads it
 * but decodes it no more; each answer is a copy of its record. A large set of records reads faster as one file
 * per record, named by the pattern (`person-{foreign_key}.json`): each fetch reads only its own.
 *
 * Each {placeholder}, and the record key, must be in the criteria as a plain name (letters, digits, -
 * and _), so a request can never reach outside the folder: validate() says so, and fetch() and
 * getCacheKey() refuse such criteria themselves (invalid_criteria), whoever calls them.
 *
 * A byte-order mark at the start of a file is not data. A CSV is read record by record: a quoted cell
 * keeps its commas, line breaks and doubled quotes ("" is "), and a row is counted by record, not line.
 * Its header names every column once: a column with no name, or a name used twice, is refused.
 */
final class FileDataSource implements DataSourceInterface
{
    private const string BOM = "\xEF\xBB\xBF";

    private readonly string $directory;

    /** @var list<string> */
    private readonly array $placeholders;

    /** @var array{path: string, hash: string, data: array<mixed>|stdClass}|null the last file of records decoded */
    private ?array $records = null;

    public function __construct(
        private readonly string $name,
        string $directory,
        private readonly string $pattern,
        private readonly int $ttlSeconds = 300,
        private readonly ?string $recordKey = null,
    ) {
        $real = realpath($directory);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException("FileDataSource \"$name\": '$directory' is not a folder.");
        }
        if (!preg_match('/\.(json|csv)$/iD', $pattern)) {
            throw new \InvalidArgumentException("FileDataSource \"$name\": the pattern must name a .json or .csv file.");
        }
        if ($recordKey !== null && preg_match('/^[a-z_][a-z0-9_]*$/iD', $recordKey) !== 1) {
            throw new \InvalidArgumentException("FileDataSource \"$name\": the record key must be a criteria name (letters, digits and _), not " . json_encode($recordKey) . '.');
        }
        if ($recordKey !== null && !str_ends_with(strtolower($pattern), '.json')) {
            throw new \InvalidArgumentException("FileDataSource \"$name\": a record key reads a JSON file of records, not a CSV.");
        }
        $this->directory = $real;
        preg_match_all('/\{([a-z_][a-z0-9_]*)\}/i', $pattern, $m);
        $this->placeholders = array_values(array_unique([...$m[1], ...($recordKey === null ? [] : [$recordKey])]));
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function validate(array $criteria): array
    {
        $errors = [];
        foreach ($this->placeholders as $key) {
            $value = $criteria[$key] ?? null;
            if ($value === null || $value === '') {
                $errors[] = "\"$key\" is required.";
            } elseif (!(is_string($value) || is_int($value)) || preg_match('/^[A-Za-z0-9_-]+$/D', (string) $value) !== 1) {
                $errors[] = "\"$key\" must be a plain name (letters, digits, - and _).";
            }
        }
        return $errors;
    }

    /** @throws DataSourceException invalid_criteria, for criteria validate() refuses */
    public function getCacheKey(array $criteria): string
    {
        // Every input that changes the answer: the file it resolves to, and the record in it.
        return $this->fileName($criteria) . ($this->recordKey === null ? '' : '#' . (string) ($criteria[$this->recordKey] ?? ''));
    }

    public function getCacheTTL(): int
    {
        return $this->ttlSeconds;
    }

    public function fetch(array $criteria = []): array
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . $this->fileName($criteria);
        if (!is_file($path)) {
            throw DataSourceException::noRecord($this->name, 'there is no file ' . basename($path) . '.');
        }
        $text = file_get_contents($path);
        if ($text === false) {
            throw DataSourceException::fetchFailed($this->name, new RuntimeException("$path could not be read"));
        }
        if (str_starts_with($text, self::BOM)) {
            $text = substr($text, strlen(self::BOM));
        }

        if (str_ends_with(strtolower($path), '.json')) {
            if ($this->recordKey === null) {
                return self::top($this->decode($text, $path));
            }
            $hash = hash('xxh128', $text);
            if ($this->records === null || $this->records['path'] !== $path || $this->records['hash'] !== $hash) {
                $this->records = null;
                $this->records = ['path' => $path, 'hash' => $hash, 'data' => $this->decode($text, $path)];
            }
            return $this->record($this->records['data'], basename($path), (string) $criteria[$this->recordKey]);
        }
        return $this->csvRows($text, basename($path));
    }

    /**
     * A JSON file, decoded with its objects kept: an empty {} stays an object and {"0": "a"} an object, as
     * JSON.parse reads the same file in the browser; only the answer's own top level becomes an array.
     *
     * @return array<mixed>|stdClass
     */
    private function decode(string $text, string $path): array|stdClass
    {
        try {
            $data = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw DataSourceException::invalidDataFormat($this->name, basename($path) . ' is not valid JSON (' . $e->getMessage() . ').');
        }
        if (!is_array($data) && !$data instanceof stdClass) {
            throw DataSourceException::invalidDataFormat($this->name, basename($path) . ' does not hold a JSON object or list.');
        }
        return $data;
    }

    /**
     * The record under `$key` in a file of records, a copy (the file stays as decoded for the next fetch): the
     * file must be a JSON object, and the record an object or a list.
     *
     * @param array<mixed>|stdClass $data the file, decoded with its objects kept
     * @return array<mixed>
     */
    private function record(array|stdClass $data, string $file, string $key): array
    {
        if (!$data instanceof stdClass) {
            throw DataSourceException::invalidDataFormat($this->name, "$file does not hold a JSON object of records, each under its key.");
        }
        if (!property_exists($data, $key)) {
            throw DataSourceException::noRecord($this->name, "$file has no record " . json_encode($key) . '.');
        }
        $record = $data->{$key};
        if (!is_array($record) && !$record instanceof stdClass) {
            throw DataSourceException::invalidDataFormat($this->name, "$file's record " . json_encode($key) . ' is not a JSON object or list.');
        }
        return self::top(unserialize(serialize($record), ['allowed_classes' => [stdClass::class]]));
    }

    /**
     * An answer's top level as the array a source answers (an object's members by name, a list as it
     * is); every object inside it stays an object, so {} is never read as [] nor {"0": "a"} as ["a"].
     *
     * @param array<mixed>|stdClass $value
     * @return array<mixed>
     */
    private static function top(array|stdClass $value): array
    {
        return $value instanceof stdClass ? get_object_vars($value) : $value;
    }

    /**
     * The file the criteria name, once validate() accepts them.
     *
     * @param array<string, mixed> $criteria
     * @throws DataSourceException invalid_criteria
     */
    private function fileName(array $criteria): string
    {
        $errors = $this->validate($criteria);
        if ($errors !== []) {
            throw DataSourceException::invalidCriteria($this->name, $errors);
        }
        return preg_replace_callback('/\{([a-z_][a-z0-9_]*)\}/i', static fn($m) => (string) ($criteria[$m[1]] ?? ''), $this->pattern) ?? $this->pattern;
    }

    /** @return list<array<string, string>> one row per record, keyed by the header row */
    private function csvRows(string $text, string $file): array
    {
        $records = $this->csvRecords($text, $file);
        $header = array_shift($records);
        if ($header === null) {
            throw DataSourceException::invalidDataFormat($this->name, "$file has no header row.");
        }
        // Each column is a field a rule reads by its name: one with no name, or a name used twice, would be
        // lost (array_combine() keeps the last of two), so the file is refused before any row is read.
        foreach ($header as $i => $name) {
            if (trim($name) === '') {
                throw DataSourceException::invalidDataFormat($this->name, "$file header: column " . ($i + 1) . ' has no name.');
            }
        }
        $twice = array_keys(array_filter(array_count_values($header), static fn(int $n): bool => $n > 1));
        if ($twice !== []) {
            throw DataSourceException::invalidDataFormat($this->name, "$file header names " . json_encode((string) $twice[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' twice: each column needs a name of its own.');
        }
        $rows = [];
        foreach ($records as $n => $cells) {
            if (count($cells) !== count($header)) {
                throw DataSourceException::invalidDataFormat($this->name, "$file row " . ($n + 2) . ' has ' . count($cells) . ' cells, the header has ' . count($header) . '.');
            }
            $rows[] = array_combine($header, $cells);
        }
        return $rows;
    }

    /**
     * The CSV's records, each a list of its cells; a line that is empty or only spaces and tabs is left
     * out. Outside quotes a line ends at \n or \r (so \r\n is one end and an empty line); a quoted cell
     * runs to its closing quote, "" in it standing for one ".
     *
     * @return list<list<string>>
     */
    private function csvRecords(string $text, string $file): array
    {
        $records = [];
        $cells = [];
        $cell = '';
        $quoted = false;
        $blank = true;
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $c = $text[$i];
            if ($quoted) {
                if ($c !== '"') {
                    $cell .= $c;
                } elseif (($text[$i + 1] ?? '') === '"') {
                    $cell .= '"';
                    $i++;
                } else {
                    $quoted = false;
                }
                continue;
            }
            if ($c === '"') {
                $quoted = true;
                $blank = false;
            } elseif ($c === ',') {
                $cells[] = $cell;
                $cell = '';
                $blank = false;
            } elseif ($c === "\n" || $c === "\r") {
                if (!$blank) {
                    $records[] = [...$cells, $cell];
                }
                [$cells, $cell, $blank] = [[], '', true];
            } else {
                $cell .= $c;
                $blank = $blank && ($c === ' ' || $c === "\t");
            }
        }
        if ($quoted) {
            throw DataSourceException::invalidDataFormat($this->name, "$file row " . (count($records) + 1) . ' has a quoted cell that never closes.');
        }
        if (!$blank) {
            $records[] = [...$cells, $cell];
        }
        return $records;
    }
}
