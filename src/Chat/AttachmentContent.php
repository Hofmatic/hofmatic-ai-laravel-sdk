<?php

declare(strict_types=1);

namespace Hofmatic\AI\Chat;

use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use RuntimeException;
use Symfony\Component\Process\Process;

final class AttachmentContent
{
    private const PAGE_CHARS = 12000;
    private const TEXT_PAGE_CHARS = 7500;

    public static function matchesType(string $contents, string $type): bool
    {
        return match ($type) {
            'xlsx' => class_exists(Xlsx::class) && class_exists(\ZipArchive::class) && str_starts_with($contents, "PK\x03\x04"),
            'pdf' => str_starts_with($contents, '%PDF-') && str_contains(substr($contents, -1024), '%%EOF')
                && (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents) === 'application/pdf',
            'txt', 'md', 'csv', 'tsv', 'json' => ! str_starts_with($contents, '%PDF-') && mb_check_encoding($contents, 'UTF-8')
                && ($type !== 'json' || json_validate($contents))
                && ! preg_match('/[\x00-\x08\x0B\x0E-\x1F\x7F]/', $contents),
            default => false,
        };
    }

    public static function name(UploadedFile $file, string $type): string
    {
        $stem = pathinfo(basename(str_replace('\\', '/', $file->getClientOriginalName())), PATHINFO_FILENAME);
        $stem = trim(preg_replace('/\pC+/u', '', strip_tags(mb_scrub($stem, 'UTF-8'))) ?? '', " .\t\n\r");

        return mb_substr($stem !== '' ? $stem : 'Bijlage', 0, 115).'.'.$type;
    }

    public static function textPage(string $contents, int $page): array
    {
        $pages = (int) ceil(mb_strlen($contents, 'UTF-8') / self::TEXT_PAGE_CHARS);
        abort_if($page > $pages, 404, 'Deze pagina staat niet in de bijlage.');

        return ['text' => mb_substr($contents, ($page - 1) * self::TEXT_PAGE_CHARS, self::TEXT_PAGE_CHARS, 'UTF-8'),
            'pages' => $pages, 'next_page' => $page < $pages ? $page + 1 : null];
    }

    /** Use the installed workbook reader. Only return literal cells, never evaluate formulas. */
    public static function workbookPage(string $contents, int $page): array
    {
        $file = tempnam(sys_get_temp_dir(), 'hofmatic-workbook-');
        abort_if($file === false || $page < 1, 422);
        try {
            abort_unless(file_put_contents($file, $contents) === strlen($contents), 409);
            $zip = new \ZipArchive;
            abort_unless($zip->open($file, \ZipArchive::RDONLY) === true, 422);
            try {
                $bytes = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $bytes += $zip->statIndex($i)['size'];
                    abort_if($bytes > 64 * 1024 * 1024, 422);
                }
            } finally {
                $zip->close();
            }
            $reader = new Xlsx;
            $reader->setReadDataOnly(true);
            $reader->setReadEmptyCells(false);
            $remaining = $page - 1;
            $info = array_values(array_filter($reader->listWorksheetInfo($file), fn ($sheet) => $sheet['totalRows'] > 0));
            foreach ($info as $index => $sheet) {
                $pages = (int) ceil($sheet['totalRows'] / 50);
                if ($remaining >= $pages) {
                    $remaining -= $pages;
                    continue;
                }
                $offset = $remaining * 50;
                $reader->setLoadSheetsOnly($sheet['worksheetName']);
                $reader->setReadFilter(new class($offset) implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
                    public function __construct(private int $offset) {}
                    public function readCell($columnAddress, $row, $worksheetName = ''): bool
                    {
                        return $row > $this->offset && $row <= $this->offset + 50;
                    }
                });
                $book = $reader->load($file);
                $tab = $book->getSheet(0);
                $cells = [];
                foreach ($tab->getCellCollection()->getCoordinates() as $address) {
                    $cells[$address] = $tab->getCell($address)->getValue();
                }
                $book->disconnectWorksheets();
                $next = $offset + 50 < $sheet['totalRows'] || $index + 1 < count($info);
                $text = json_encode($cells, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                abort_if(strlen($text) > 150000, 422);

                return ['sheet' => $sheet['worksheetName'], 'text' => $text, 'next_page' => $next ? $page + 1 : null];
            }
            abort(404);
        } catch (\PhpOffice\PhpSpreadsheet\Exception|\PhpOffice\PhpSpreadsheet\Reader\Exception) {
            abort(422, 'Dit werkboek kan niet worden gelezen.');
        } finally {
            unlink($file);
        }
    }

    public static function pdfPage(string $contents, int $page, ?string $binary): array
    {
        $file = $binary === null ? false : tempnam(sys_get_temp_dir(), 'hofmatic-private-pdf-');
        abort_if($file === false, 409, 'Lokale PDF-tekstextractie is niet beschikbaar.');
        try {
            if (file_put_contents($file, $contents) !== strlen($contents)) {
                throw new RuntimeException;
            }
            $process = new Process([$binary, '-raw', '-enc', 'UTF-8', '-eol', 'unix', '-f', (string) $page,
                '-l', (string) ($page + 1), $file, '-'], timeout: 12);
            $outputBytes = 0;
            $process->run(static function (string $type, string $chunk) use (&$outputBytes): void {
                $outputBytes += strlen($chunk);
                if ($outputBytes > 256 * 1024) {
                    throw new RuntimeException;
                }
            });
            if (! $process->isSuccessful() || ! mb_check_encoding($process->getOutput(), 'UTF-8')) {
                throw new RuntimeException;
            }
            // The second separator tells whether another page exists. Only the requested page is returned.
            $pages = explode("\f", $process->getOutput());
        } catch (RuntimeException) {
            abort(409, 'De gevraagde PDF-pagina kon niet worden gelezen.');
        } finally {
            if (isset($process) && $process->isRunning()) {
                $process->stop(0);
            }
            unlink($file);
        }
        abort_unless(count($pages) > 1, 409, 'Er kon geen volledige PDF-pagina worden teruggelezen.');
        $text = trim($pages[0]);
        abort_if(mb_strlen($text, 'UTF-8') > self::PAGE_CHARS, 422, 'Deze PDF-pagina is te lang. Voeg een uitsnede of tekstbestand toe.');

        return ['text' => $text, 'next_page' => count($pages) > 2 ? $page + 1 : null];
    }
}
