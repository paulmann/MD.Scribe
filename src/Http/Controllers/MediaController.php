<?php

/**
 * MD.Viewer 3.0 — media asset server.
 *
 * Serves images and a small allowlist of document/media types from the
 * content root through `?media=path`. This is what makes relative image
 * links work even when the content root is NOT the web root (the v3 layout).
 *
 * Security:
 *  - the same PathValidator layers as documents, plus an extension allowlist;
 *  - SVG is always an attachment (never inline — it is an HTML dialect);
 *  - xml/txt/csv/json are served as text/plain (never as a renderable type);
 *  - X-Content-Type-Options: nosniff on everything;
 *  - ETag/Last-Modified with long max-age for cacheable types.
 */

declare(strict_types=1);

namespace MdViewer\Http\Controllers;

use MdViewer\Core\App;
use MdViewer\Core\Response;

final class MediaController
{
    private const array INLINE_MIME = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'avif' => 'image/avif',
        'bmp' => 'image/bmp', 'ico' => 'image/x-icon',
        'pdf' => 'application/pdf',
        'mp4' => 'video/mp4', 'webm' => 'video/webm',
        'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'wav' => 'audio/wav',
    ];

    private const array TEXT_MIME = [
        'txt' => 'text/plain; charset=utf-8',
        'csv' => 'text/plain; charset=utf-8',
        'json' => 'text/plain; charset=utf-8',
        'xml' => 'text/plain; charset=utf-8',
    ];

    /** Extensions whose leading bytes carry a known magic number. */
    private const array SIGNED_EXTENSIONS = [
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'bmp', 'ico', 'svg',
        'pdf', 'zip', 'mp4', 'webm', 'mp3', 'ogg', 'wav',
    ];

    public function __construct(private readonly App $app)
    {
    }

    public function serve(string $relative): Response
    {
        $repo = $this->app->repo();
        $absolute = $repo->validator()->validateMedia($relative, $repo->browseDir());
        if ($absolute === null || !is_readable($absolute)) {
            return Response::text('Not found.', 404)->noStore();
        }

        $ext = strtolower(pathinfo($absolute, PATHINFO_EXTENSION));
        if (!$this->signatureMatches($absolute, $ext)) {
            $this->app->logger->warning('media signature mismatch', ['path' => $relative, 'ext' => $ext]);

            return Response::text('Not found.', 404)->noStore();
        }
        $stat = @stat($absolute);
        $mtime = is_array($stat) ? (int) $stat['mtime'] : time();
        $size = is_array($stat) ? (int) $stat['size'] : 0;
        $etag = '"' . substr(hash('sha256', $absolute . '|' . $mtime . '|' . $size), 0, 32) . '"';

        $ifNoneMatch = $this->app->request->header('If-None-Match');
        if ($ifNoneMatch !== null && trim($ifNoneMatch) === $etag) {
            return new Response('', 304, ['ETag' => $etag, 'Cache-Control' => 'public, max-age=604800']);
        }

        $name = basename($absolute);
        $ascii = str_replace(['"', '\\'], '_', (string) preg_replace('/[^\x20-\x7E]/', '_', $name));

        // SVG and archives are always attachments.
        if (in_array($ext, ['svg', 'zip'], true)) {
            return new Response((string) file_get_contents($absolute), 200, [
                'Content-Type' => $ext === 'svg' ? 'image/svg+xml' : 'application/zip',
                'Content-Disposition' => 'attachment; filename="' . ($ascii !== '' ? $ascii : 'download') . '"',
                'X-Content-Type-Options' => 'nosniff',
                'ETag' => $etag,
                'Cache-Control' => 'public, max-age=604800',
                'Content-Length' => (string) $size,
            ]);
        }

        if (isset(self::INLINE_MIME[$ext])) {
            return new Response((string) file_get_contents($absolute), 200, [
                'Content-Type' => self::INLINE_MIME[$ext],
                'X-Content-Type-Options' => 'nosniff',
                'ETag' => $etag,
                'Last-Modified' => gmdate('D, d M Y H:i:s', $mtime) . ' GMT',
                'Cache-Control' => 'public, max-age=604800',
                'Content-Length' => (string) $size,
            ]);
        }

        if (isset(self::TEXT_MIME[$ext])) {
            return new Response((string) file_get_contents($absolute), 200, [
                'Content-Type' => self::TEXT_MIME[$ext],
                'X-Content-Type-Options' => 'nosniff',
                'ETag' => $etag,
                'Cache-Control' => 'public, max-age=3600',
                'Content-Length' => (string) $size,
            ]);
        }

        return Response::text('Not found.', 404)->noStore();
    }

    /**
     * Do the leading bytes match the type the extension claims?
     *
     * The allowlist and the symlink check decide *which* files may be served;
     * this decides that the served file is what it says it is — a text file
     * renamed to .png or an HTML page renamed to .svg never reaches the browser
     * under an image MIME type. Text formats (txt/csv/json/xml) are not sniffed:
     * they are served as text/plain and have no magic number.
     */
    private function signatureMatches(string $path, string $ext): bool
    {
        if (!in_array($ext, self::SIGNED_EXTENSIONS, true)) {
            return true;
        }
        $head = $this->head($path, 1024);
        if ($head === '') {
            return false;
        }

        return match ($ext) {
            'png' => str_starts_with($head, "\x89PNG\r\n\x1a\n"),
            'jpg', 'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'gif' => str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a'),
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'avif' => preg_match('/^.{4}ftyp(?:avif|avis)/s', $head) === 1,
            'bmp' => str_starts_with($head, 'BM'),
            'ico' => str_starts_with($head, "\x00\x00\x01\x00") || str_starts_with($head, "\x00\x00\x02\x00"),
            'pdf' => str_starts_with($head, '%PDF-'),
            'zip' => in_array(substr($head, 0, 4), ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true),
            'mp4' => substr($head, 4, 4) === 'ftyp',
            'webm' => str_starts_with($head, "\x1A\x45\xDF\xA3"),
            'mp3' => str_starts_with($head, 'ID3') || (strlen($head) > 1 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0),
            'ogg' => str_starts_with($head, 'OggS'),
            'wav' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE',
            'svg' => $this->isSvgDocument($head),
        };
    }

    /** An SVG must begin as an SVG document — not as an HTML page with an <svg> blob. */
    private function isSvgDocument(string $head): bool
    {
        $text = (string) preg_replace('/^(?:\xEF\xBB\xBF|\s+|<!--[\s\S]*?-->)+/', '', $head);
        if (preg_match('/^<svg[\s>\/]/i', $text) === 1 || preg_match('/^<!doctype\s+svg/i', $text) === 1) {
            return true;
        }

        return preg_match('/^<\?xml\b/i', $text) === 1 && preg_match('/<svg[\s>\/]/i', $text) === 1;
    }

    private function head(string $path, int $bytes): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }
        $head = (string) @fread($handle, $bytes);
        fclose($handle);

        return $head;
    }
}
