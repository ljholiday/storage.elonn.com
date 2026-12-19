<?php

declare(strict_types=1);

namespace App\Storage;

use App\Http\Response;

/** Sends a bounded byte range from an open Resource file. */
final class ResourceTransfer
{
    public static function response(array $resource, string $method, string $range): Response
    {
        $file = $resource['file'];
        $length = $resource['metadata']['length'];
        $type = $resource['metadata']['type'];
        $headers = [
            'Content-Type' => $type,
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'private, no-store, no-transform',
        ];
        $start = 0;
        $end = $length - 1;
        $status = 200;
        if ($method === 'GET' && $range !== '') {
            if (preg_match('/^bytes=([0-9]{0,18})-([0-9]{0,18})$/D', $range, $m) !== 1
                || ($m[1] === '' && ($m[2] === '' || (int) $m[2] === 0))) {
                fclose($file);
                return Response::stream(416, $headers + ['Content-Range' => "bytes */$length"], null);
            }
            if ($m[1] === '') {
                $start = max(0, $length - (int) $m[2]);
            } else {
                $start = (int) $m[1];
                $end = $m[2] === '' ? $end : min($end, (int) $m[2]);
            }
            if ($start > $end) {
                fclose($file);
                return Response::stream(416, $headers + ['Content-Range' => "bytes */$length"], null);
            }
            $status = 206;
            $headers['Content-Range'] = "bytes $start-$end/$length";
        }
        $remaining = $end - $start + 1;
        $headers['Content-Length'] = (string) $remaining;
        if ($method === 'HEAD') {
            fclose($file);
            return Response::stream($status, $headers, null);
        }
        if (fseek($file, $start) !== 0) {
            fclose($file);
            return Response::json(['error' => 'Resource unavailable.'], 503);
        }
        return Response::stream($status, $headers, static function () use ($file, $remaining): void {
            try {
                while ($remaining > 0 && !connection_aborted()) {
                    $chunk = fread($file, min(65536, $remaining));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $remaining -= strlen($chunk);
                    flush();
                }
            } finally {
                fclose($file);
            }
        });
    }
}
