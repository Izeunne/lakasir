<?php

namespace App\Http\Controllers;

use App\Models\Tenants\Printer;
use Illuminate\Http\Request;

class PrinterController extends Controller
{
    public function index()
    {
        return $this->buildResponse()
            ->setData(Printer::all())
            ->setMessage('Data retrieved successfully')
            ->present();
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required',
            'ip_address' => 'required',
            'port' => 'nullable',
            'driver' => 'required',
        ]);

        Printer::create($request->all());

        return $this->buildResponse()
            ->setMessage('Data saved successfully')
            ->present();
    }

    public function update(Request $request, Printer $printer)
    {
        $request->validate([
            'name' => 'required',
            'ip_address' => 'required',
            'port' => 'nullable',
            'driver' => 'required',
        ]);

        $printer->update($request->all());

        return $this->buildResponse()
            ->setMessage('Data updated successfully')
            ->present();
    }

    public function destroy(Printer $printer)
    {
        $printer->delete();

        return $this->buildResponse()
            ->setMessage('Data deleted successfully')
            ->present();
    }

    /**
     * Relay raw ESC/POS bytes directly to a registered LAN/TCP thermal printer.
     */
    public function lanRelay(Request $request)
    {
        $validated = $request->validate([
            'target' => ['required', 'string', 'max:120'],
            'raw_base64' => ['required', 'string'],
        ]);

        $target = trim($validated['target']);

        // Security: Only allow connecting to an active LAN printer registered in the database
        $printer = Printer::query()
            ->where('connection_type', 'lan')
            ->where(function ($q) use ($target) {
                $q->where('device_id', $target)
                    ->orWhere('name', $target);
            })
            ->first();

        if (! $printer) {
            return response()->json([
                'success' => false,
                'message' => "Printer LAN '{$target}' tidak terdaftar di pengaturan printer.",
            ], 404);
        }

        $endpoint = trim((string) $printer->device_id);
        $host = $printer->ip_address;
        $port = (int) ($printer->port ?: 9100);

        if (empty($host) && str_contains($endpoint, ':')) {
            [$parsedHost, $parsedPort] = explode(':', $endpoint, 2);
            $host = trim($parsedHost);
            $port = is_numeric($parsedPort) ? (int) $parsedPort : 9100;
        } elseif (empty($host)) {
            $host = $endpoint;
        }

        if (empty($host) || $port <= 0 || $port > 65535) {
            return response()->json([
                'success' => false,
                'message' => 'Konfigurasi IP/Port printer LAN tidak valid.',
            ], 422);
        }

        $bytes = base64_decode($validated['raw_base64'], true);
        if ($bytes === false || $bytes === '') {
            return response()->json([
                'success' => false,
                'message' => 'Payload ESC/POS tidak valid.',
            ], 422);
        }

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, 3.0);

        if (! $socket) {
            return response()->json([
                'success' => false,
                'message' => "Gagal terhubung ke printer LAN {$host}:{$port} — {$errstr} ({$errno})",
            ], 502);
        }

        stream_set_timeout($socket, 3);
        $written = @fwrite($socket, $bytes);
        @fflush($socket);
        @fclose($socket);

        return response()->json([
            'success' => true,
            'host' => $host,
            'port' => $port,
            'bytes_sent' => $written ?: strlen($bytes),
        ]);
    }
}
