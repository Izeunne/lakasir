<x-filament-panels::page>
  @php
    $connectedMobilePrinters = \App\Models\Tenants\MobilePrinter::where('is_connected', true)->orderBy('device_name')->get();
    $activeStations = \App\Models\Tenants\Printer::active()->orderBy('id')->get();
  @endphp

  {{-- Status Card Integrasi Mobile Print Bridge --}}
  <div class="rounded-xl border border-gray-200/90 bg-white p-4 shadow-2xs dark:border-gray-800 dark:bg-gray-900">
    <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
      <div class="flex items-center gap-3">
        <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-lakasir-primary/10 text-lakasir-primary">
          <x-heroicon-o-device-phone-mobile class="h-5 w-5" />
        </div>
        <div>
          <div class="flex items-center gap-2 flex-wrap">
            <h3 class="text-sm font-bold text-gray-900 dark:text-white">
              {{ __('Mataverse Mobile Print Bridge') }}
            </h3>
            @if ($connectedMobilePrinters->isNotEmpty())
              <span class="inline-flex items-center gap-1.5 rounded-full bg-success-50 dark:bg-success-950/40 px-2 py-0.5 text-[11px] font-bold text-success-700 dark:text-success-400">
                <span class="h-1.5 w-1.5 rounded-full bg-success-500 animate-pulse"></span>
                {{ $connectedMobilePrinters->count() }} {{ __('Printer Mobile Terhubung') }}
              </span>
            @else
              <span class="inline-flex items-center gap-1 rounded-full bg-gray-100 dark:bg-gray-800 px-2 py-0.5 text-[11px] font-medium text-gray-500 dark:text-gray-400">
                ● {{ __('Standby / Menunggu Aplikasi Mobile') }}
              </span>
            @endif
          </div>
          <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
            {{ __('Mendukung printer thermal Bluetooth, LAN Network, dan USB langsung dari HP/Tablet Android atau browser.') }}
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2 shrink-0">
        <x-filament::button
          type="button"
          color="gray"
          size="sm"
          icon="heroicon-o-arrow-path"
          onclick="syncMobileBridgePrinters()">
          {{ __('Sinkron Mobile') }}
        </x-filament::button>

        @if ($connectedMobilePrinters->isNotEmpty())
          <x-filament::button
            type="button"
            color="danger"
            size="sm"
            outlined
            icon="heroicon-o-trash"
            wire:click="resetMobilePrinters"
            wire:confirm="{{ __('Bersihkan semua printer mobile yang tidak terikat pada station printer?') }}">
            {{ __('Bersihkan') }}
          </x-filament::button>
        @endif

        <x-filament::button
          tag="a"
          href="/print-client.html"
          target="_blank"
          color="gray"
          size="sm"
          icon="heroicon-o-qr-code">
          {{ __('Setup & QR') }}
        </x-filament::button>

        <x-filament::button
          tag="a"
          href="{{ \App\Filament\Tenant\Pages\DownloadApp::getUrl() }}"
          color="gray"
          size="sm"
          icon="heroicon-o-arrow-down-tray">
          {{ __('Unduh APK') }}
        </x-filament::button>
      </div>
    </div>

    @if ($connectedMobilePrinters->isNotEmpty())
      <div class="mt-3.5 pt-3 border-t border-gray-100 dark:border-gray-800 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5">
        @foreach ($connectedMobilePrinters as $mp)
          @php
            $typeLabel = match (strtolower($mp->connection_type ?? '')) {
              'bluetooth' => 'Bluetooth',
              'lan', 'network', 'ethernet' => 'LAN',
              'usb' => 'USB',
              default => strtoupper($mp->connection_type ?: 'Printer'),
            };
          @endphp
          <div class="flex items-center justify-between rounded-lg border border-gray-200/80 bg-gray-50/70 px-3 py-2 text-xs dark:border-gray-700/60 dark:bg-gray-800/50">
            <div class="min-w-0 pr-2">
              <div class="flex items-center gap-1.5">
                <span class="font-bold text-gray-900 dark:text-white truncate">{{ $mp->device_name }}</span>
                <span class="rounded bg-gray-200/80 px-1 py-0.2 text-[10px] font-semibold text-gray-700 dark:bg-gray-700 dark:text-gray-300">{{ $typeLabel }}</span>
              </div>
              <p class="text-[11px] text-gray-500 dark:text-gray-400 font-mono truncate">{{ $mp->device_id }} • {{ $mp->paper_width }}</p>
            </div>
            <div class="flex items-center gap-1.5 shrink-0">
              <span class="inline-flex h-2 w-2 rounded-full bg-success-500 shrink-0" title="Online"></span>
              <button
                type="button"
                wire:click="deleteMobilePrinter({{ $mp->id }})"
                wire:confirm="{{ __('Hapus perangkat :name dari daftar printer mobile?', ['name' => $mp->device_name]) }}"
                class="text-gray-400 hover:text-danger-600 transition p-0.5 rounded"
                title="{{ __('Hapus perangkat ini') }}">
                <x-heroicon-m-x-mark class="h-4 w-4" />
              </button>
            </div>
          </div>
        @endforeach
      </div>
    @endif
  </div>

  {{-- Tabel Manajemen Station Multi-Printer --}}
  <div>
    {{ $this->table }}
  </div>
</x-filament-panels::page>

@script
<script>
  // Simpan daftar printer aktif ke localStorage untuk akses instan di halaman Kasir
  const initialPrinters = @js($activeStations->map(fn ($p) => [
    'id' => $p->id,
    'name' => $p->name,
    'printerId' => $p->device_id,
    'device_id' => $p->device_id,
    'device_name' => $p->device_name,
    'driver' => $p->connection_type,
    'paper_width' => $p->paper_width,
    'print_all_categories' => (bool) $p->print_all_categories,
    'category_ids' => array_map('intval', $p->category_ids ?? []),
    'show_price' => (bool) $p->show_price,
    'show_header' => (bool) ($p->show_header ?? true),
    'header' => $p->header,
    'footer' => $p->footer,
    'copies' => (int) $p->copies,
  ])->values());

  if (initialPrinters && initialPrinters.length > 0) {
    localStorage.setItem('printers_multi', JSON.stringify(initialPrinters));
    localStorage.setItem('printer', JSON.stringify(initialPrinters[0]));
  }

  $wire.on('printers-config-updated', ({ printers }) => {
    if (Array.isArray(printers)) {
      localStorage.setItem('printers_multi', JSON.stringify(printers));
      if (printers.length > 0) {
        localStorage.setItem('printer', JSON.stringify(printers[0]));
      }
    }
  });

  // Fungsi sinkronisasi langsung jika dibuka di dalam WebView Android LakasirBridge / MataverseBridge
  window.syncMobileBridgePrinters = function () {
    const bridge = window.MataverseBridge || window.LakasirBridge;
    if (bridge && typeof bridge.getConnectedPrinters === 'function') {
      try {
        const raw = bridge.getConnectedPrinters();
        const parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
        if (Array.isArray(parsed) && parsed.length > 0) {
          $wire.syncFromMobileBridge(parsed, 'Mataverse Android WebView');
          return;
        }
      } catch (e) {
        console.warn('Gagal membaca getConnectedPrinters dari Bridge:', e);
      }
    }
    // Jika dibuka di browser biasa atau bridge belum mengembalikan printer, panggil refresh dari database
    $wire.refreshMobilePrinters();
  };

  // Jalankan auto-detect saat halaman dibuka di Android WebView
  function runAutoDetectPrinters() {
    const bridge = window.MataverseBridge || window.LakasirBridge;
    if (bridge && typeof bridge.getConnectedPrinters === 'function') {
      try {
        const raw = bridge.getConnectedPrinters();
        const parsed = typeof raw === 'string' ? JSON.parse(raw) : raw;
        if (Array.isArray(parsed) && parsed.length > 0) {
          $wire.syncFromMobileBridge(parsed, 'Mataverse Android WebView');
        }
      } catch (e) {
        console.warn('Auto-detect error:', e);
      }
    }
  }

  runAutoDetectPrinters();
  setTimeout(runAutoDetectPrinters, 600);

  // Handler Test Cetak per Station (mendukung Virtual Simulator & Direct Bridge)
  $wire.on('trigger-station-test-print', async (eventData) => {
    const payload = Array.isArray(eventData) ? eventData[0] : eventData;
    if (!payload || !payload.printer) return;

    const st = payload.printer;
    const paperWidth = st.paper_width || '58mm';
    const divider = paperWidth === '80mm'
      ? '------------------------------------------------'
      : '-------------------------------';

    try {
      const targetId = st.device_id || st.name || 'kasir';

      const printer = new Printer(targetId, paperWidth, st.connection_type || st.driver);
      let action = printer.font('a').align('center');

      if (st.show_price) {
        // Format Struk dengan Harga (Kasir — tanpa qty di depan nama menu)
        action.size(1)
          .text(st.name.toUpperCase())
          .size(0)
          .text(st.header || 'Struk Pembayaran Kasir')
          .align('left')
          .text(divider)
          .table(['Station', st.name])
          .table(['Perangkat', st.device_name || st.device_id])
          .table(['Kategori', st.categories || 'Semua Kategori'])
          .table(['Waktu', new Date().toLocaleTimeString()])
          .text(divider)
          .text('Nasi Goreng Spesial')
          .table(['  1 x Rp 25.000', 'Rp 25.000'])
          .text('Es Teh Manis')
          .table(['  2 x Rp 6.000', 'Rp 12.000'])
          .text(divider)
          .table(['TOTAL', 'Rp 37.000'])
          .text(divider)
          .align('center')
          .text(st.footer || 'Terima Kasih');

        await action.cut(0).print(st.device_id || 'kasir');
      } else {
        // Format Nota Checker Petugas Tanpa Harga (Dapur / Bar — lega & panjang proporsional)
        window.buildStationCheckerTicket(action, {
          paperWidth: paperWidth,
          stationName: st.name || 'DAPUR',
          header: st.header,
          footer: st.footer,
          orderNumber: 'TEST/01/' + new Date().toTimeString().slice(0, 5).replace(':', ''),
          orderTime: new Date(),
          cashierName: @js(auth()->user()?->name ?? 'KASIR'),
          orderType: 'Dine In',
          tableNumber: '05',
          items: [
            { qty: 1, name: 'ES TELER' },
            { qty: 1, name: 'ES CAMPUR', note: 'Contoh catatan pesanan' },
          ],
        });

        await action.cut(4).print(st.device_id || 'kasir');
      }
    } catch (e) {
      console.error('Error station test print:', e);
    }
  });
</script>
@endscript
