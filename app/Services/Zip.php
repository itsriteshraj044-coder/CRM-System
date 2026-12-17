<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Minimal ZIP reader/writer used for .xlsx export and import, so Excel support works even on shared
 * hosting without PHP's zip extension. Only needs zlib (gzdeflate/gzinflate), which is near-universal.
 * Supports "stored" and "deflate" entries, no ZIP64 / encryption (never produced by Excel for sheets).
 */
final class Zip
{
    /** Per-entry decompressed size cap: protects against zip bombs. */
    public const MAX_ENTRY_BYTES = 100 * 1048576;

    /** @param array<string,string> $files name => contents */
    public static function build(array $files): string
    {
        $deflate = function_exists('gzdeflate');
        [$time, $date] = self::dosTime(time());
        $out = '';
        $central = '';
        foreach ($files as $name => $data) {
            $crc = crc32($data);
            $packed = $deflate ? (string) gzdeflate($data, 6) : $data;
            $method = $deflate ? 8 : 0;
            $offset = strlen($out);
            $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, $method, $time, $date, $crc, strlen($packed), strlen($data), strlen($name), 0) . $name . $packed;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, $method, $time, $date, $crc, strlen($packed), strlen($data), strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        }
        $count = count($files);
        return $out . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen($central), strlen($out), 0);
    }

    /**
     * Read every entry of a ZIP archive.
     * @return array<string,string> name => contents
     */
    public static function read(string $path): array
    {
        $bin = (string) @file_get_contents($path);
        // End-of-central-directory record: within the last 64 KB + 22 bytes.
        $eocd = strrpos(substr($bin, -65558), "PK\x05\x06");
        if ($eocd === false) {
            throw new \RuntimeException('Not a valid ZIP / Excel file.');
        }
        $eocd += max(0, strlen($bin) - 65558);
        $e = unpack('Vsig/vdisk/vcdDisk/vdiskEntries/ventries/VcdSize/VcdOffset', substr($bin, $eocd, 22));
        $pos = $e['cdOffset'];
        $files = [];
        for ($i = 0; $i < $e['entries']; $i++) {
            $h = unpack('Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen/vclen/vdisk/viattr/Veattr/Voffset', substr($bin, $pos, 46));
            if (!$h || $h['sig'] !== 0x02014b50) {
                throw new \RuntimeException('Corrupt ZIP directory.');
            }
            $name = substr($bin, $pos + 46, $h['nlen']);
            $pos += 46 + $h['nlen'] + $h['xlen'] + $h['clen'];
            if (str_ends_with($name, '/')) {
                continue;
            }
            if ($h['size'] > self::MAX_ENTRY_BYTES || $h['flags'] & 1) {
                throw new \RuntimeException('The file is encrypted or too large to import.');
            }
            $l = unpack('Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vsize/vnlen/vxlen', substr($bin, $h['offset'], 30));
            if (!$l || $l['sig'] !== 0x04034b50) {
                throw new \RuntimeException('Corrupt ZIP entry.');
            }
            $raw = substr($bin, $h['offset'] + 30 + $l['nlen'] + $l['xlen'], $h['csize']);
            $data = match ($h['method']) {
                0 => $raw,
                8 => function_exists('gzinflate') ? @gzinflate($raw, max(1, $h['size'])) : false,
                default => false,
            };
            if ($data === false) {
                throw new \RuntimeException('Unsupported compression in the uploaded file.');
            }
            $files[$name] = $data;
        }
        return $files;
    }

    /** @return array{int,int} [dos time, dos date] */
    private static function dosTime(int $ts): array
    {
        $d = getdate($ts);
        return [($d['hours'] << 11) | ($d['minutes'] << 5) | intdiv($d['seconds'], 2), (max(0, $d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday']];
    }
}
