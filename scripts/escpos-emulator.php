<?php

/**
 * Emulator Printer Thermal Jaringan (RAW ESC/POS TCP Port 9100)
 *
 * Cara pakai:
 *   php scripts/escpos-emulator.php
 *   php scripts/escpos-emulator.php 9100
 *
 * Lalu arahkan pengaturan printer LAN / Aplikasi Mobile Mataverse ke:
 *   IP: <IP Lokal Komputer Anda>  Port: 9100
 */

$port = isset($argv[1]) && is_numeric($argv[1]) ? (int) $argv[1] : 9100;
$host = '0.0.0.0';

$socket = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
if (! $socket) {
    fwrite(STDERR, "Gagal membuka port TCP {$port}: {$errstr} ({$errno})\n");
    fwrite(STDERR, "Tips: Coba port lain, misal: php scripts/escpos-emulator.php 9101\n");
    exit(1);
}

$logDir = dirname(__DIR__) . '/storage/logs/virtual-prints';
if (! is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}

// Cari IP lokal Wi-Fi/LAN agar mudah dimasukkan ke HP Android
$localIp = gethostbyname(gethostname());
echo "========================================================\n";
echo "  🖨️  MATAVERSE ESC/POS THERMAL PRINTER EMULATOR AKTIF\n";
echo "========================================================\n";
echo "  Listening  : {$host}:{$port}\n";
echo "  IP Lokal   : {$localIp}:{$port} (masukkan di LAN / App Mobile)\n";
echo "  Folder Log : storage/logs/virtual-prints/\n";
echo "  Tekan Ctrl+C untuk berhenti.\n";
echo "========================================================\n\n";

$jobCount = 0;

while ($conn = @stream_socket_accept($socket, -1, $peerName)) {
    $jobCount++;
    $raw = '';
    stream_set_timeout($conn, 2);

    while (! feof($conn)) {
        $chunk = fread($conn, 8192);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $raw .= $chunk;
    }
    fclose($conn);

    $byteLen = strlen($raw);
    $timestamp = date('Y-m-d H:i:s');
    $fileStamp = date('Ymd_His') . '_' . str_pad((string) $jobCount, 3, '0', STR_PAD_LEFT);

    // Bersihkan byte kontrol ESC/POS menjadi teks struk yang rapi dibaca
    $clean = preg_replace('/\x1b\x61[\x00-\x02]/', '', $raw) ?? $raw; // alignment
    $clean = preg_replace('/\x1b\x45[\x00-\x01]/', '', $clean) ?? $clean; // bold
    $clean = preg_replace('/\x1d\x21[\x00-\xff]/', '', $clean) ?? $clean; // char size
    $clean = preg_replace('/\x1d\x56[\x00-\xff][\x00-\xff]?/', "\n--- [AUTO CUT KERTAS] ---\n", $clean) ?? $clean;
    $clean = preg_replace('/\x1b\x70[\x00-\xff]{3}/', "\n--- [BUKA LACI KASIR / CASH DRAWER] ---\n", $clean) ?? $clean;
    $clean = preg_replace('/\x1b[\x00-\x7f]/', '', $clean) ?? $clean;
    $clean = preg_replace('/\x1d[\x00-\x7f]/', '', $clean) ?? $clean;
    $clean = preg_replace('/[\x00-\x08\x0b-\x1f\x7f]/', '', $clean) ?? $clean;

    @file_put_contents("{$logDir}/receipt_{$fileStamp}.txt", $clean);
    @file_put_contents("{$logDir}/receipt_{$fileStamp}.bin", $raw);

    echo "\n┌──────────────────────────────────────────────────────┐\n";
    echo sprintf("│ CETAK #%d | %s | Dari: %s (%d bytes)\n", $jobCount, $timestamp, $peerName ?: 'client', $byteLen);
    echo "├──────────────────────────────────────────────────────┤\n";
    foreach (explode("\n", rtrim($clean, "\r\n")) as $line) {
        echo '│ ' . rtrim($line, "\r") . "\n";
    }
    echo "└──────────────────────────────────────────────────────┘\n";
    echo "  ✔ Tersimpan di: storage/logs/virtual-prints/receipt_{$fileStamp}.txt\n";
}
