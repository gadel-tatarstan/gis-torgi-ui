<?php

namespace App;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\StreamInterface;

class DocumentService
{
    private const STORAGE_DIR = 'app/documents';

    private const TORGİ_FILE_URL = 'https://torgi.gov.ru/new/file-store/v1/';

    private const IMAGE_URL = 'https://torgi.gov.ru/new/image-preview/v1/';

    private const OFFICE_EXTENSIONS = [
        'docx', 'doc', 'xlsx', 'xls', 'pptx', 'ppt',
        'odt', 'ods', 'odp', 'rtf', 'csv', 'txt',
    ];

    private ?string $libreOfficeBinary = null;

    private bool $libreOfficeResolved = false;

    /**
     * Check whether LibreOffice is installed and available for conversions.
     */
    public function isLibreOfficeAvailable(): bool
    {
        return $this->resolveLibreOfficeBinary() !== null;
    }

    /**
     * Get a file for preview — returns local PDF path if available,
     * otherwise downloads, converts (if needed), and caches.
     */
    public function getFileForPreview(string $fileId, string $fileName): ?string
    {
        $storagePath = $this->getStoragePath();
        $cachedPdf = $storagePath.'/'.$fileId.'.pdf';
        $cachedOriginal = $storagePath.'/'.$fileId.'.'.pathinfo($fileName, PATHINFO_EXTENSION);

        // 1. Return cached PDF if exists
        if (File::exists($cachedPdf)) {
            return $cachedPdf;
        }

        // 2. Check if it's already a PDF
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            if (File::exists($cachedOriginal)) {
                return $cachedOriginal;
            }

            return $this->downloadAndCache($fileId, $fileName);
        }

        // 3. Check if it's an office document that needs conversion
        if (in_array($ext, self::OFFICE_EXTENSIONS, true)) {
            if (! $this->isLibreOfficeAvailable()) {
                return null;
            }

            // Return cached original if we already converted it
            if (File::exists($cachedOriginal)) {
                // Re-convert only if PDF doesn't exist
                if (! File::exists($cachedPdf)) {
                    $this->convertToPdf($cachedOriginal, $cachedPdf);
                }

                return $cachedPdf;
            }

            // Download, cache, then convert
            $originalPath = $this->downloadAndCache($fileId, $fileName);
            if ($originalPath) {
                $this->convertToPdf($originalPath, $cachedPdf);

                return $cachedPdf;
            }
        }

        // 4. Non-office file — just download and serve
        return $this->downloadAndCache($fileId, $fileName);
    }

    /**
     * Get the original file (without conversion), downloading it if needed.
     */
    public function getOriginalFile(string $fileId, string $fileName): ?string
    {
        return $this->downloadAndCache($fileId, $fileName);
    }

    /**
     * Get a source for streaming an original file to the client.
     * Returns a cached local file when it exists, otherwise opens a remote stream from torgi.
     *
     * @return array{path: ?string, stream: ?StreamInterface, size: ?int, mime: string, cache_path: ?string}|null
     */
    public function getOriginalFileSource(string $fileId, string $fileName): ?array
    {
        $storagePath = $this->getStoragePath();
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $localPath = $storagePath.'/'.$fileId.'.'.$ext;

        if (File::exists($localPath)) {
            return [
                'path' => $localPath,
                'stream' => null,
                'size' => filesize($localPath) ?: null,
                'mime' => $this->getMimeType($localPath),
                'cache_path' => null,
            ];
        }

        try {
            $response = Http::withOptions(['stream' => true, 'verify' => false])
                ->timeout(0)
                ->connectTimeout(30)
                ->get(self::TORGİ_FILE_URL.$fileId);

            if ($response->failed()) {
                Log::error('Document download failed', [
                    'file_id' => $fileId,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $contentLength = $response->header('Content-Length');
            $contentType = $response->header('Content-Type');

            return [
                'path' => null,
                'stream' => $response->toPsrResponse()->getBody(),
                'size' => is_numeric($contentLength) ? (int) $contentLength : null,
                'mime' => $contentType !== '' ? $contentType : 'application/octet-stream',
                'cache_path' => $localPath,
            ];
        } catch (\Exception $e) {
            Log::error('Document download exception', [
                'file_id' => $fileId,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Download file from torgi.gov.ru and save to local storage.
     */
    private function downloadAndCache(string $fileId, string $fileName): ?string
    {
        $storagePath = $this->getStoragePath();
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $localPath = $storagePath.'/'.$fileId.'.'.$ext;

        if (File::exists($localPath)) {
            return $localPath;
        }

        try {
            $response = Http::timeout(60)->withOptions(['verify' => false])->get(self::TORGİ_FILE_URL.$fileId);

            if ($response->failed()) {
                Log::error('Document download failed', [
                    'file_id' => $fileId,
                    'status' => $response->status(),
                ]);

                return null;
            }

            File::makeDirectory($storagePath, 0755, true, true);
            File::put($localPath, $response->body());

            return $localPath;
        } catch (\Exception $e) {
            Log::error('Document download exception', [
                'file_id' => $fileId,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Get a lot image for preview — downloads from torgi.gov.ru and caches locally.
     * Cached files are named by image id so cleanup can remove them with the lot.
     */
    public function getImageForPreview(string $imageId, ?string $resize = null): ?string
    {
        if (! preg_match('/^[A-Za-z0-9_-]+$/', $imageId)) {
            return null;
        }

        if ($resize !== null && ! preg_match('/^\d+x\d+!?$/', $resize)) {
            $resize = null;
        }

        $storagePath = $this->getStoragePath();
        $variant = $resize ?? 'original';
        $localPath = $storagePath.'/'.$imageId.'.'.$variant.'.image';

        if (File::exists($localPath)) {
            return $localPath;
        }

        try {
            $params = ['disposition' => 'inline'];
            if ($resize !== null) {
                $params['resize'] = $resize;
            }

            $response = Http::timeout(30)->withOptions(['verify' => false])->get(self::IMAGE_URL.$imageId, $params);

            if ($response->failed() || $response->body() === '') {
                Log::error('Image download failed', [
                    'image_id' => $imageId,
                    'status' => $response->status(),
                ]);

                return null;
            }

            File::makeDirectory($storagePath, 0755, true, true);
            File::put($localPath, $response->body());

            return $localPath;
        } catch (\Exception $e) {
            Log::error('Image download exception', [
                'image_id' => $imageId,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Find the LibreOffice executable if it is installed.
     */
    private function resolveLibreOfficeBinary(): ?string
    {
        if ($this->libreOfficeResolved) {
            return $this->libreOfficeBinary;
        }

        $this->libreOfficeResolved = true;
        $candidates = [];

        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['ProgramFiles', 'ProgramFiles(x86)', 'LOCALAPPDATA'] as $envName) {
                $base = getenv($envName);
                if (! $base) {
                    continue;
                }
                $candidates[] = $base.'\\LibreOffice\\program\\soffice.exe';
                if ($envName === 'LOCALAPPDATA') {
                    $candidates[] = $base.'\\Programs\\LibreOffice\\program\\soffice.exe';
                }
            }

            $found = $this->findBinaryInPath('where libreoffice 2>NUL');
            if ($found !== null) {
                $candidates[] = $found;
            }
            $found = $this->findBinaryInPath('where soffice 2>NUL');
            if ($found !== null) {
                $candidates[] = $found;
            }
        } else {
            $candidates = [
                '/usr/bin/libreoffice',
                '/usr/local/bin/libreoffice',
                '/usr/bin/soffice',
                '/usr/local/bin/soffice',
                '/snap/bin/libreoffice',
                '/opt/libreoffice/program/soffice',
                '/usr/lib/libreoffice/program/soffice',
            ];

            foreach (['libreoffice', 'soffice'] as $name) {
                $found = $this->findBinaryInPath('command -v '.$name.' 2>/dev/null');
                if ($found !== null) {
                    $candidates[] = $found;
                }
            }
        }

        foreach ($candidates as $candidate) {
            if (PHP_OS_FAMILY === 'Windows') {
                if (is_file($candidate)) {
                    $this->libreOfficeBinary = $candidate;

                    return $this->libreOfficeBinary;
                }
            } elseif (is_file($candidate) && is_executable($candidate)) {
                $this->libreOfficeBinary = $candidate;

                return $this->libreOfficeBinary;
            }
        }

        return null;
    }

    /**
     * Run a lookup command and return the first non-empty output line.
     */
    private function findBinaryInPath(string $command): ?string
    {
        if (! function_exists('exec')) {
            return null;
        }

        $output = [];
        $returnCode = 1;
        exec($command, $output, $returnCode);

        foreach ($output as $line) {
            $line = trim($line);
            if ($line !== '') {
                return $line;
            }
        }

        return null;
    }

    /**
     * Convert an office document to PDF using LibreOffice headless.
     */
    private function convertToPdf(string $inputPath, string $outputPdfPath): bool
    {
        $binary = $this->resolveLibreOfficeBinary();

        if ($binary === null) {
            return false;
        }

        $outputDir = pathinfo($outputPdfPath, PATHINFO_DIRNAME);

        try {
            $command = sprintf(
                '%s --headless --norestore --convert-to pdf --outdir %s %s 2>&1',
                escapeshellarg($binary),
                escapeshellarg($outputDir),
                escapeshellarg($inputPath),
            );

            Log::info('Converting document to PDF', ['input' => $inputPath]);

            exec($command, $output, $returnCode);

            if ($returnCode !== 0) {
                Log::error('LibreOffice conversion failed', [
                    'input' => $inputPath,
                    'return_code' => $returnCode,
                    'output' => implode("\n", $output),
                ]);

                return false;
            }

            // LibreOffice outputs file with .pdf extension in the same directory
            $expectedPdf = pathinfo($inputPath, PATHINFO_FILENAME).'.pdf';
            $generatedPdf = $outputDir.'/'.$expectedPdf;

            if (File::exists($generatedPdf) && $generatedPdf !== $outputPdfPath) {
                File::move($generatedPdf, $outputPdfPath);
            }

            Log::info('PDF conversion successful', ['output' => $outputPdfPath]);

            return true;
        } catch (\Exception $e) {
            Log::error('PDF conversion exception', [
                'input' => $inputPath,
                'message' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function getStoragePath(): string
    {
        return storage_path(self::STORAGE_DIR);
    }

    /**
     * Check if a file extension is an office document type.
     */
    public function isOfficeDocument(string $fileName): bool
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return in_array($ext, self::OFFICE_EXTENSIONS);
    }

    /**
     * Check if a file is a PDF.
     */
    public function isPdf(string $fileName): bool
    {
        return strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === 'pdf';
    }

    /**
     * Get the MIME type for a file.
     */
    public function getMimeType(string $filePath): string
    {
        $mime = mime_content_type($filePath);

        return $mime ?: 'application/octet-stream';
    }
}
