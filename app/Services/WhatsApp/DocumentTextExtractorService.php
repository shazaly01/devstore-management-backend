<?php

namespace App\Services\WhatsApp;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Support\Facades\Log;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use RuntimeException;
use Throwable;
use ZipArchive;

class DocumentTextExtractorService
{
    public const MAX_CHARS = 12000;
    public const MAX_DOCX_UNCOMPRESSED_BYTES = 5 * 1024 * 1024; // 5MB حماية من Zip Bomb
    public const MAX_SPREADSHEET_ROWS = 150;
    public const MAX_SPREADSHEET_COLS = 20;

    /**
     * هل هذا الملف مستند نصي/مكتبي يمكن استخراج نصه محلياً بـ PHP دون إرساله كمحتوى ثنائي للـ AI؟
     */
    public function canExtractLocally(string $mimeType, string $filename = ''): bool
    {
        $mime = strtolower(trim((string) strtok($mimeType, ';')));
        $ext  = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        $localMimes = [
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-excel',
            'text/csv',
            'application/csv',
            'text/plain',
        ];

        $localExtensions = ['docx', 'xlsx', 'xls', 'csv', 'txt'];

        return in_array($mime, $localMimes, true) || in_array($ext, $localExtensions, true);
    }

    /**
     * استخراج النص المنظم من ملف DOCX / XLSX / XLS / CSV / TXT مع حدود أمان صارمة.
     */
    public function extract(string $filePath, string $mimeType, string $filename = ''): ?string
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return null;
        }

        $mime = strtolower(trim((string) strtok($mimeType, ';')));
        $ext  = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        try {
            $text = match (true) {
                $ext === 'docx' || $mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
                    => $this->extractDocx($filePath),

                in_array($ext, ['xlsx', 'xls'], true)
                || in_array($mime, [
                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/vnd.ms-excel',
                ], true)
                    => $this->extractSpreadsheet($filePath),

                in_array($ext, ['csv', 'txt'], true)
                || in_array($mime, ['text/csv', 'application/csv', 'text/plain'], true)
                    => $this->extractPlainText($filePath),

                default => null,
            };

            if ($text === null) {
                return null;
            }

            $normalized = $this->normalizeText($text);

            return $normalized !== '' ? $normalized : null;
        } catch (Throwable $e) {
            Log::warning('⚠️ [WA-DocExtractor] فشل استخراج نص المستند محلياً', [
                'filename' => $filename,
                'mime'     => $mime,
                'error'    => $e->getMessage(),
            ]);

            return null;
        }
    }

    protected function extractDocx(string $filePath): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('ZipArchive extension is not available.');
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new RuntimeException('Unable to open DOCX archive.');
        }

        try {
            $stat = $zip->statName('word/document.xml');
            if ($stat === false) {
                throw new RuntimeException('word/document.xml not found in DOCX.');
            }

            if (($stat['size'] ?? 0) > self::MAX_DOCX_UNCOMPRESSED_BYTES) {
                throw new RuntimeException('DOCX uncompressed XML exceeds safe limit.');
            }

            $xml = $zip->getFromName('word/document.xml');
            if (!is_string($xml) || $xml === '') {
                throw new RuntimeException('Empty word/document.xml.');
            }
        } finally {
            $zip->close();
        }

        $dom = new DOMDocument();
        $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if (!$loaded) {
            throw new RuntimeException('Invalid XML inside DOCX.');
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $lines = [];
        $body  = $xpath->query('/w:document/w:body')->item(0);
        if (!$body) {
            return '';
        }

        /** @var DOMNode $child */
        foreach ($body->childNodes as $child) {
            if (!$child instanceof DOMElement) {
                continue;
            }

            if ($child->localName === 'p') {
                $paragraphText = $this->readWordNodeText($xpath, $child);
                if ($paragraphText !== '') {
                    $lines[] = $paragraphText;
                }
            } elseif ($child->localName === 'tbl') {
                $rows = $xpath->query('./w:tr', $child);
                if (!$rows) {
                    continue;
                }

                foreach ($rows as $row) {
                    $cells     = $xpath->query('./w:tc', $row);
                    $cellTexts = [];
                    if ($cells) {
                        foreach ($cells as $cell) {
                            $cellText = $this->readWordNodeText($xpath, $cell);
                            if ($cellText !== '') {
                                $cellTexts[] = $cellText;
                            }
                        }
                    }

                    if (!empty($cellTexts)) {
                        $lines[] = implode(' | ', $cellTexts);
                    }
                }
            }
        }

        return implode("\n", $lines);
    }

    protected function readWordNodeText(DOMXPath $xpath, DOMNode $node): string
    {
        $textNodes = $xpath->query('.//w:t', $node);
        if (!$textNodes) {
            return '';
        }

        $buffer = '';
        foreach ($textNodes as $t) {
            $buffer .= $t->nodeValue;
        }

        return trim((string) preg_replace('/[ \t]+/u', ' ', $buffer));
    }

    protected function extractSpreadsheet(string $filePath): string
    {
        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class(self::MAX_SPREADSHEET_ROWS, self::MAX_SPREADSHEET_COLS) implements IReadFilter {
            public function __construct(
                private readonly int $maxRow,
                private readonly int $maxCol
            ) {}

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                if ($row > $this->maxRow) {
                    return false;
                }

                $colIndex = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress);

                return $colIndex <= $this->maxCol;
            }
        });

        $spreadsheet = $reader->load($filePath);
        $lines       = [];

        try {
            $sheet = $spreadsheet->getSheet(0);
            foreach ($sheet->toArray(null, true, true, false) as $rowValues) {
                $cleaned = [];
                foreach ($rowValues as $cell) {
                    $val = trim((string) ($cell ?? ''));
                    if ($val !== '') {
                        $cleaned[] = $val;
                    }
                }

                if (!empty($cleaned)) {
                    $lines[] = implode(' | ', $cleaned);
                }

                if (count($lines) >= self::MAX_SPREADSHEET_ROWS) {
                    break;
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
            unset($spreadsheet);
        }

        return implode("\n", $lines);
    }

    protected function extractPlainText(string $filePath): string
    {
        $content = file_get_contents($filePath, false, null, 0, self::MAX_CHARS * 4);
        if (!is_string($content)) {
            return '';
        }

        // إزالة UTF-8 BOM إن وجد
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);

        if (!mb_check_encoding($content, 'UTF-8')) {
            $converted = mb_convert_encoding($content, 'UTF-8', 'Windows-1256,ISO-8859-1');
            $content   = is_string($converted) ? $converted : $content;
        }

        return $content;
    }

    protected function normalizeText(string $text): string
    {
        $text = (string) preg_replace('/\R+/u', "\n", $text);
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);

        return trim(mb_substr($text, 0, self::MAX_CHARS));
    }
}
