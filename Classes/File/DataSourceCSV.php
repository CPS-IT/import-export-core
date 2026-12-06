<?php

declare(strict_types=1);

/*
 * This file is part of the package cpsit/import-export-core.
 *
 * It is free software; you can redistribute it and/or modify it under the terms
 * of the GNU General Public License, either version 2 of the License, or (at
 * your option) any later version.
 *
 * For the full license information, please read the LICENSE file that was
 * distributed with this source code.
 */

namespace CPSIT\ImportExportCore\File;

use CPSIT\ImportExportCore\Attribute\AsComponent;
use CPSIT\ImportExportCore\ConfigurableInterface;
use CPSIT\ImportExportCore\ConfigurableTrait;
use CPSIT\ImportExportCore\Exception\MissingResourceException;
use CPSIT\ImportExportCore\Exception\ParseException;
use CPSIT\ImportExportCore\LoggingInterface;
use CPSIT\ImportExportCore\LoggingTrait;
use CPSIT\ImportExportCore\Messaging\Message;
use CPSIT\ImportExportCore\Persistence\DataSourceInterface;
use CPSIT\ImportExportCore\Persistence\ResumableSourceInterface;
use CPSIT\ImportExportCore\Resource\FileResourceLoader;
use CPSIT\ImportExportCore\Resource\FileTypePolicy;
use CPSIT\ImportExportCore\Resource\ResourceLoaderInterface;
use CPSIT\ImportExportCore\Stream\ResourceStream;

/**
 * Reads records from a CSV file, one record per row.
 *
 * The file is read row by row, so large files are not held in memory. Empty
 * rows are skipped. A UTF-8 byte order mark at the start of the file is
 * removed. A row with more or fewer values than fields is skipped and
 * reported as error 1795200501 with its row number, or, with `strict`, ends
 * the task with a `ParseException`. Rows are counted in the file, including
 * the header and empty rows; a value with line breaks is part of one row.
 * If the header row has duplicate column names, only the last column of each
 * name is used; this is reported once per read as warning 1795200504 with
 * the names. With `strict`, duplicate column names end the task with a
 * `ParseException` (1795200505) before the first record is read.
 *
 * With `recordNumberField`, each record gets its number: 1 for the first
 * row that is not empty after the header. Empty rows are not counted; rows
 * skipped for a wrong number of values are counted, so the numbers can have
 * gaps.
 *
 * The source is resumable: the cursor holds the number and the position of
 * the last record read, so an interrupted task continues after it.
 *
 * `file` must have one of the allowed file types (`FileTypePolicy`), by
 * default `csv`, `tsv` or `txt`. The application can pass other types as
 * constructor argument. Executable files are never allowed.
 */
#[AsComponent('source.csv@1')]
class DataSourceCSV implements DataSourceInterface, ConfigurableInterface, ResumableSourceInterface, LoggingInterface
{
    /**
     * @var list<string>
     */
    public const array DEFAULT_FILE_EXTENSIONS = ['csv', 'tsv', 'txt'];

    use ConfigurableTrait;
    use LoggingTrait;

    public const string KEY_HEADER = 'header';
    public const string KEY_ENCODING = 'encoding';
    public const string KEY_RECORD_NUMBER_FIELD = 'recordNumberField';
    public const string KEY_STRICT = 'strict';
    public const string DEFAULT_ENCODING = 'UTF-8';

    /**
     * Encodings that keep delimiter, enclosure and line breaks as single
     * bytes, so the file can be split into rows before converting values.
     */
    public const array SUPPORTED_ENCODINGS = [
        'UTF-8', 'ASCII',
        'ISO-8859-1', 'ISO-8859-2', 'ISO-8859-3', 'ISO-8859-4', 'ISO-8859-5', 'ISO-8859-6', 'ISO-8859-7',
        'ISO-8859-8', 'ISO-8859-9', 'ISO-8859-10', 'ISO-8859-13', 'ISO-8859-14', 'ISO-8859-15', 'ISO-8859-16',
        'Windows-1251', 'Windows-1252', 'Windows-1254', 'CP850',
    ];
    public const string BYTE_ORDER_MARK = "\xEF\xBB\xBF";
    public const int ERROR_INVALID_ROW = 1795200501;
    public const int ERROR_INVALID_CURSOR = 1795200502;
    public const int ERROR_INVALID_CONFIGURATION = 1795200503;
    public const int WARNING_DUPLICATE_COLUMNS = 1795200504;
    public const int ERROR_DUPLICATE_COLUMNS = 1795200505;

    public const array ERROR_CODES = [
        self::ERROR_INVALID_ROW => [
            'Invalid row',
            'Row %d of "%s" has %d values, but there are %d fields. The row is skipped.',
        ],
    ];

    protected readonly ResourceLoaderInterface $resourceLoader;

    protected readonly FileTypePolicy $fileTypes;

    protected string $cursor = '';

    protected string $resumeCursor = '';

    /**
     * @param FileTypePolicy|null $fileTypes allowed types of `file`; default: `DEFAULT_FILE_EXTENSIONS`
     */
    public function __construct(?ResourceLoaderInterface $resourceLoader = null, ?FileTypePolicy $fileTypes = null)
    {
        $this->resourceLoader = $resourceLoader ?? new FileResourceLoader();
        $this->fileTypes = $fileTypes ?? new FileTypePolicy(self::DEFAULT_FILE_EXTENSIONS);
    }

    public function isConfigurationValid(array $configuration): bool
    {
        if (!ResourceLocation::isValid($configuration) || !CsvFormat::isValid($configuration)) {
            return false;
        }
        foreach ([self::KEY_HEADER, self::KEY_STRICT] as $key) {
            if (isset($configuration[$key]) && !\is_bool($configuration[$key])) {
                return false;
            }
        }
        if (isset($configuration[self::KEY_RECORD_NUMBER_FIELD])
            && (!\is_string($configuration[self::KEY_RECORD_NUMBER_FIELD]) || $configuration[self::KEY_RECORD_NUMBER_FIELD] === '')
        ) {
            return false;
        }

        return !isset($configuration[self::KEY_ENCODING]) || self::isSupportedEncoding($configuration[self::KEY_ENCODING]);
    }

    /**
     * @throws MissingResourceException
     * @throws ParseException with `strict`, for a row with a wrong number of values or duplicate column names in the header row
     * @return \Generator<array<string, mixed>>
     */
    public function getRecords(array $configuration): iterable
    {
        if (!$this->isConfigurationValid($configuration)) {
            throw new \UnexpectedValueException('Invalid configuration for the CSV data source.', self::ERROR_INVALID_CONFIGURATION);
        }
        $location = ResourceLocation::fromConfiguration($configuration);
        if (ResourceLocation::isFile($configuration)) {
            $this->fileTypes->assertAllowed($location);
        }
        $format = CsvFormat::fromConfiguration($configuration);
        $fields = CsvFormat::fields($configuration);
        $header = $configuration[self::KEY_HEADER] ?? $fields === null;
        $encoding = self::sourceEncoding($configuration[self::KEY_ENCODING] ?? self::DEFAULT_ENCODING);
        $strict = ($configuration[self::KEY_STRICT] ?? false) === true;
        $recordNumberField = $configuration[self::KEY_RECORD_NUMBER_FIELD] ?? null;
        $recordNumberField = \is_string($recordNumberField) ? $recordNumberField : null;
        [$resumeRecord, $resumeRow, $resumeOffset] = $this->parseCursor($this->resumeCursor);
        $this->cursor = $this->resumeCursor;

        $handle = ResourceStream::toResource($this->resourceLoader->open($location), true);
        try {
            if (fread($handle, 3) !== self::BYTE_ORDER_MARK) {
                rewind($handle);
            }
            $rowNumber = 0;
            if ($header) {
                $row = $this->readRow($handle, $format, $encoding, $rowNumber);
                if ($row === null) {
                    return;
                }
                if ($fields === null) {
                    $fields = array_map(static fn (?string $value): string => (string)$value, $row);
                    $this->reportDuplicateColumns($fields, $location, $strict);
                }
            }

            $recordNumber = 0;
            if ($resumeRecord > 0) {
                if (fseek($handle, $resumeOffset) !== 0) {
                    throw new \UnexpectedValueException(
                        \sprintf('Cannot resume reading "%s" at cursor "%s".', $location, $this->resumeCursor),
                        self::ERROR_INVALID_CURSOR
                    );
                }
                $recordNumber = $resumeRecord;
                $rowNumber = $resumeRow;
            }

            while (($row = $this->readRow($handle, $format, $encoding, $rowNumber)) !== null) {
                ++$recordNumber;
                $this->cursor = $recordNumber . ':' . $rowNumber . ':' . (int)ftell($handle);
                $fields ??= array_map(strval(...), array_keys($row));
                if (\count($row) !== \count($fields)) {
                    if ($strict) {
                        throw new ParseException(
                            \sprintf(
                                'Row %d of "%s" has %d values, but there are %d fields.',
                                $rowNumber,
                                $location,
                                \count($row),
                                \count($fields)
                            ),
                            self::ERROR_INVALID_ROW
                        );
                    }
                    $this->logError(self::ERROR_INVALID_ROW, [$rowNumber, $location, \count($row), \count($fields)]);
                    continue;
                }
                $record = array_combine($fields, $row);
                if ($recordNumberField !== null) {
                    $record[$recordNumberField] = $recordNumber;
                }

                yield $record;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Returns `<record number>:<row number>:<byte offset>` after the last
     * record read, or ''.
     */
    public function getCursor(): string
    {
        return $this->cursor;
    }

    public function resumeFrom(string $cursor): void
    {
        $this->parseCursor($cursor);
        $this->resumeCursor = $cursor;
    }

    /**
     * Reports duplicate column names of the header row as warning. Only the
     * last column of each name is used. With `strict`, throws instead.
     *
     * @param list<string> $fields
     * @throws ParseException with `strict`, if there are duplicate column names
     */
    private function reportDuplicateColumns(array $fields, string $location, bool $strict): void
    {
        $duplicates = array_keys(array_filter(array_count_values($fields), static fn (int $count): bool => $count > 1));
        if ($duplicates === []) {
            return;
        }
        $names = implode(', ', array_map(static fn (int|string $name): string => '"' . $name . '"', $duplicates));
        if ($strict) {
            throw new ParseException(
                \sprintf('The header row of "%s" has duplicate column names: %s.', $location, $names),
                self::ERROR_DUPLICATE_COLUMNS
            );
        }
        $this->logMessage(
            'Duplicate column names',
            \sprintf(
                'The header row of "%s" has duplicate column names: %s. Only the last column of each name is used.',
                $location,
                $names
            ),
            Message::SEVERITY_WARNING,
            self::WARNING_DUPLICATE_COLUMNS
        );
    }

    /**
     * Reads the next row that is not empty. `$rowNumber` counts rows of the
     * file including empty ones; a value with line breaks is one row.
     *
     * @param resource $handle
     * @return list<string|null>|null null at the end of the file
     */
    protected function readRow($handle, CsvFormat $format, ?string $encoding, int &$rowNumber): ?array
    {
        while (($row = fgetcsv($handle, null, $format->delimiter, $format->enclosure, $format->escape)) !== false) {
            ++$rowNumber;
            if ($row === [null]) {
                continue;
            }
            if ($encoding !== null) {
                $row = array_map(
                    static fn (?string $value): ?string => $value === null ? null : (string)mb_convert_encoding($value, 'UTF-8', $encoding),
                    $row
                );
            }

            return $row;
        }

        return null;
    }

    /**
     * @return array{int, int, int} record number, row number and byte offset
     */
    protected function parseCursor(string $cursor): array
    {
        if ($cursor === '') {
            return [0, 0, 0];
        }
        if (preg_match('/^(\d+):(\d+):(\d+)$/D', $cursor, $matches) !== 1) {
            throw new \UnexpectedValueException(
                \sprintf('Invalid cursor "%s" for the CSV data source.', $cursor),
                self::ERROR_INVALID_CURSOR
            );
        }

        return [(int)$matches[1], (int)$matches[2], (int)$matches[3]];
    }

    private static function isSupportedEncoding(mixed $encoding): bool
    {
        if (!\is_string($encoding) || self::canonicalEncoding($encoding) === null) {
            return false;
        }

        return self::sourceEncoding($encoding) === null || \function_exists('mb_convert_encoding');
    }

    private static function canonicalEncoding(string $encoding): ?string
    {
        foreach (self::SUPPORTED_ENCODINGS as $supported) {
            if (strcasecmp($supported, $encoding) === 0) {
                return $supported;
            }
        }

        return null;
    }

    /**
     * Returns the encoding to convert from, or null if no conversion is needed.
     */
    private static function sourceEncoding(mixed $encoding): ?string
    {
        $canonical = \is_string($encoding) ? self::canonicalEncoding($encoding) : null;

        return $canonical === null || $canonical === 'UTF-8' || $canonical === 'ASCII' ? null : $canonical;
    }
}
