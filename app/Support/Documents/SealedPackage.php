<?php

declare(strict_types=1);

namespace App\Support\Documents;

use RuntimeException;
use ZipArchive;

/**
 * A zip whose manifest lists the SHA-256 of every file in it (Doc 17 SEC-03). The manifest's own
 * hash goes into the audit entry of the export, so a changed package can be told from the real one.
 */
final class SealedPackage
{
    /** @var array<string, string> */
    private array $files = [];

    /** @var array<string, string> name => path of a scratch file, for what may be large */
    private array $large = [];

    public function __construct(private readonly string $watermark) {}

    public function __destruct()
    {
        array_map(static fn (string $path): bool => @unlink($path), $this->large);
    }

    /**
     * CSV written row by row, so that a long list never stands in memory. It begins with a
     * byte-order mark, so that a spreadsheet opens Amharic right, and a cell that begins like a
     * formula is made harmless.
     *
     * @param  list<string>  $head
     * @param  iterable<list<string|int|null>>  $rows
     */
    public function addCsv(string $name, array $head, iterable $rows): void
    {
        $this->large[$name] = $path = self::scratch();
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new RuntimeException('could not open a scratch file for the CSV');
        }
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $head, escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(static fn (string|int|null $cell): string => preg_match('/^[=+\-@\t\r]/', (string) $cell) === 1 ? "'".$cell : (string) $cell, $row), escape: '');
        }
        fclose($out);
    }

    /**
     * `{"watermark": …, "<list>": [ … ]}`, written row by row.
     *
     * @param  iterable<array<string, mixed>>  $rows
     */
    public function addRows(string $name, string $list, iterable $rows): void
    {
        $this->large[$name] = $path = self::scratch();
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new RuntimeException('could not open a scratch file for the list');
        }
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        fwrite($out, '{"watermark": '.json_encode($this->watermark, $flags).', '.json_encode($list, $flags).': [');
        $glue = "\n  ";
        foreach ($rows as $row) {
            fwrite($out, $glue.json_encode($row, $flags));
            $glue = ",\n  ";
        }
        fwrite($out, "\n]}\n");
        fclose($out);
    }

    public function add(string $name, string $contents): void
    {
        $this->files[$name] = $contents;
    }

    /** @param array<array-key, mixed> $data */
    public function addJson(string $name, array $data): void
    {
        $this->add($name, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
    }

    /**
     * @param  array<string, mixed>  $about  what the package is, for its manifest
     * @return array{path: string, manifest: array<string, mixed>, manifest_sha256: string} the zip is a scratch file; whoever asked for it removes it
     */
    public function build(array $about): array
    {
        $sums = [];
        foreach ($this->large as $name => $path) {
            $sums[$name] = ['sha256' => (string) hash_file('sha256', $path), 'bytes' => (int) filesize($path)];
        }
        foreach ($this->files as $name => $contents) {
            $sums[$name] = ['sha256' => hash('sha256', $contents), 'bytes' => strlen($contents)];
        }
        $manifest = ['watermark' => $this->watermark] + $about + ['files' => $sums];
        $json = json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";

        $path = self::scratch();
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($this->large as $name => $file) {
            $zip->addFile($file, $name);
        }
        foreach ($this->files + ['manifest.json' => $json] as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        if (! $zip->close()) {
            throw new RuntimeException('could not write the package');
        }

        return ['path' => $path, 'manifest' => $manifest, 'manifest_sha256' => hash('sha256', $json)];
    }

    private static function scratch(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'package-');

        return $path === false ? throw new RuntimeException('could not allocate a scratch file for the package') : $path;
    }
}
