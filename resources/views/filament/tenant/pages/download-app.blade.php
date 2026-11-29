<x-filament-panels::page>
  @php
    $apk = $this->getApkInfo();
  @endphp

  {{-- Status & Summary Banner --}}
  <div class="rounded-xl border border-gray-200/90 bg-white p-5 shadow-2xs dark:border-gray-800 dark:bg-gray-900">
    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
      <div class="flex items-start sm:items-center gap-4">
        <div class="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-primary-500/10 text-primary-600 dark:text-primary-400">
          <x-heroicon-o-device-phone-mobile class="h-8 w-8" />
        </div>
        <div>
          <div class="flex items-center gap-2.5 flex-wrap">
            <h2 class="text-lg font-bold text-gray-900 dark:text-white">
              Lakasir Bridge (Android POS Companion)
            </h2>
            @if ($apk['exists'])
              <span class="inline-flex items-center gap-1.5 rounded-full bg-success-50 dark:bg-success-950/40 px-2.5 py-0.5 text-xs font-bold text-success-700 dark:text-success-400">
                <span class="h-2 w-2 rounded-full bg-success-500 animate-pulse"></span>
                {{ __('Tersedia untuk Diunduh') }}
              </span>
            @else
              <span class="inline-flex items-center gap-1 rounded-full bg-danger-50 dark:bg-danger-950/40 px-2.5 py-0.5 text-xs font-semibold text-danger-700 dark:text-danger-400">
                {{ __('File APK Belum Tersedia') }}
              </span>
            @endif
          </div>
          <p class="text-sm text-gray-500 dark:text-gray-400 mt-1 max-w-2xl">
            {{ __('Aplikasi Android untuk menghubungkan tablet/smartphone kasir ke printer thermal Bluetooth, USB, dan LAN secara real-time tanpa popup konfirmasi browser.') }}
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2.5 shrink-0 flex-wrap">
        @if ($apk['exists'])
          <x-filament::button
            tag="a"
            href="{{ $apk['downloadUrl'] }}"
            download="lakasir-bridge.apk"
            size="lg"
            color="primary"
            icon="heroicon-o-arrow-down-tray">
            {{ __('Unduh APK (:size)', ['size' => $apk['size']]) }}
          </x-filament::button>
        @endif

        <x-filament::button
          tag="a"
          href="{{ $apk['setupUrl'] }}"
          target="_blank"
          size="lg"
          color="gray"
          icon="heroicon-o-qr-code">
          {{ __('Setup Mobile Bridge') }}
        </x-filament::button>
      </div>
    </div>
  </div>

  {{-- Main Grid: Left (File Detail & Features), Right (QR Code & Install Guide) --}}
  <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

    {{-- Kolom Kiri: Spesifikasi File & Fitur --}}
    <div class="lg:col-span-2 space-y-6">

      {{-- Card Detail File --}}
      <div class="rounded-xl border border-gray-200/90 bg-white p-5 shadow-2xs dark:border-gray-800 dark:bg-gray-900">
        <h3 class="text-base font-semibold text-gray-900 dark:text-white mb-4 flex items-center gap-2">
          <x-heroicon-o-information-circle class="h-5 w-5 text-primary-500" />
          {{ __('Informasi Paket APK') }}
        </h3>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
          <div class="rounded-lg bg-gray-50 p-3.5 dark:bg-gray-800/60">
            <span class="text-xs font-medium text-gray-500 dark:text-gray-400 block">{{ __('Nama File') }}</span>
            <span class="font-mono font-semibold text-gray-900 dark:text-white mt-0.5 block">{{ $apk['fileName'] }}</span>
          </div>

          <div class="rounded-lg bg-gray-50 p-3.5 dark:bg-gray-800/60">
            <span class="text-xs font-medium text-gray-500 dark:text-gray-400 block">{{ __('Ukuran Berkas') }}</span>
            <span class="font-semibold text-gray-900 dark:text-white mt-0.5 block">{{ $apk['size'] }}</span>
          </div>

          <div class="rounded-lg bg-gray-50 p-3.5 dark:bg-gray-800/60">
            <span class="text-xs font-medium text-gray-500 dark:text-gray-400 block">{{ __('Terakhir Diperbarui') }}</span>
            <span class="font-semibold text-gray-900 dark:text-white mt-0.5 block">{{ $apk['lastModified'] }}</span>
          </div>

          <div class="rounded-lg bg-gray-50 p-3.5 dark:bg-gray-800/60">
            <span class="text-xs font-medium text-gray-500 dark:text-gray-400 block">{{ __('Kompatibilitas Sistem') }}</span>
            <span class="font-semibold text-gray-900 dark:text-white mt-0.5 block">Android 7.0+ (Nougat / Tablet / POS)</span>
          </div>
        </div>

        <div class="mt-4 pt-4 border-t border-gray-100 dark:border-gray-800 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <div class="text-xs text-gray-500 dark:text-gray-400 font-mono break-all">
            {{ $apk['downloadUrl'] }}
          </div>
          <div class="flex items-center gap-2 shrink-0">
            <x-filament::button
              type="button"
              color="gray"
              size="xs"
              icon="heroicon-o-clipboard-document"
              onclick="navigator.clipboard.writeText('{{ $apk['downloadUrl'] }}'); alert('{{ __('Link unduhan berhasil disalin!') }}');">
              {{ __('Salin Tautan') }}
            </x-filament::button>

            @if ($apk['exists'])
              <x-filament::button
                type="button"
                wire:click="download"
                color="primary"
                size="xs"
                icon="heroicon-o-arrow-down-tray">
                {{ __('Unduh Langsung') }}
              </x-filament::button>
            @endif
          </div>
        </div>
      </div>

      {{-- Card Fitur Utama --}}
      <div class="rounded-xl border border-gray-200/90 bg-white p-5 shadow-2xs dark:border-gray-800 dark:bg-gray-900">
        <h3 class="text-base font-semibold text-gray-900 dark:text-white mb-4 flex items-center gap-2">
          <x-heroicon-o-sparkles class="h-5 w-5 text-primary-500" />
          {{ __('Keunggulan Menggunakan Lakasir Bridge') }}
        </h3>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div class="flex items-start gap-3 p-3 rounded-lg border border-gray-100 dark:border-gray-800">
            <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-blue-50 text-blue-600 dark:bg-blue-950/40 dark:text-blue-400">
              <x-heroicon-o-printer class="h-5 w-5" />
            </div>
            <div>
              <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Cetak Instan Bluetooth & LAN') }}</h4>
              <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                {{ __('Mendukung printer thermal 58mm & 80mm Bluetooth portabel, USB OTG, maupun jaringan LAN kabel/WiFi.') }}
              </p>
            </div>
          </div>

          <div class="flex items-start gap-3 p-3 rounded-lg border border-gray-100 dark:border-gray-800">
            <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-green-50 text-green-600 dark:bg-green-950/40 dark:text-green-400">
              <x-heroicon-o-bolt class="h-5 w-5" />
            </div>
            <div>
              <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Tanpa Dialog Print Browser') }}</h4>
              <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                {{ __('Struk langsung keluar seketika tombol bayar ditekan di kasir, mempercepat antrean transaksi.') }}
              </p>
            </div>
          </div>

          <div class="flex items-start gap-3 p-3 rounded-lg border border-gray-100 dark:border-gray-800">
            <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-amber-50 text-amber-600 dark:bg-amber-950/40 dark:text-amber-400">
              <x-heroicon-o-arrows-pointing-out class="h-5 w-5" />
            </div>
            <div>
              <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Multi-Station Routing') }}</h4>
              <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                {{ __('Pisahkan struk pelanggan di kasir dan pesanan menu makanan otomatis tercetak di printer dapur/bar.') }}
              </p>
            </div>
          </div>

          <div class="flex items-start gap-3 p-3 rounded-lg border border-gray-100 dark:border-gray-800">
            <div class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-purple-50 text-purple-600 dark:bg-purple-950/40 dark:text-purple-400">
              <x-heroicon-o-arrow-path class="h-5 w-5" />
            </div>
            <div>
              <h4 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Sinkronisasi Status Otomatis') }}</h4>
              <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                {{ __('Daftar printer yang dipasangkan pada Android akan langsung terbaca pada menu Pengaturan Printer.') }}
              </p>
            </div>
          </div>
        </div>
      </div>

    </div>

    {{-- Kolom Kanan: QR Code Scanner & Petunjuk Instalasi --}}
    <div class="space-y-6">

      {{-- Card QR Code Download --}}
      <div class="rounded-xl border border-gray-200/90 bg-white p-5 shadow-2xs dark:border-gray-800 dark:bg-gray-900 text-center">
        <h3 class="text-base font-semibold text-gray-900 dark:text-white mb-1 flex items-center justify-center gap-2">
          <x-heroicon-o-qr-code class="h-5 w-5 text-primary-500" />
          {{ __('Scan untuk Unduh di Tablet / HP') }}
        </h3>
        <p class="text-xs text-gray-500 dark:text-gray-400 mb-4">
          {{ __('Arahkan kamera smartphone atau tablet kasir untuk mengunduh berkas APK secara langsung.') }}
        </p>

        <div class="inline-flex items-center justify-center rounded-2xl bg-white p-3 border border-gray-200 shadow-xs dark:border-gray-700">
          <img
            src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data={{ urlencode($apk['downloadUrl']) }}"
            alt="QR Code Unduh Lakasir Bridge APK"
            class="h-48 w-48 rounded-lg"
            loading="lazy"
            onerror="this.style.display='none'; document.getElementById('qr-fallback-box').style.display='block';"
          />
          <div id="qr-fallback-box" style="display: none;" class="h-48 w-48 flex flex-col items-center justify-center text-xs text-gray-500 p-2">
            <x-heroicon-o-link class="h-8 w-8 text-gray-400 mb-1" />
            <span>{{ __('Gunakan tautan langsung di bawah') }}</span>
          </div>
        </div>

        <div class="mt-4">
          <x-filament::button
            tag="a"
            href="{{ $apk['downloadUrl'] }}"
            download="lakasir-bridge.apk"
            color="primary"
            size="sm"
            class="w-full justify-center"
            icon="heroicon-o-arrow-down-tray">
            {{ __('Download File APK') }}
          </x-filament::button>
        </div>
      </div>

      {{-- Card Petunjuk Instalasi --}}
      <div class="rounded-xl border border-gray-200/90 bg-white p-5 shadow-2xs dark:border-gray-800 dark:bg-gray-900">
        <h3 class="text-sm font-bold text-gray-900 dark:text-white mb-3 flex items-center gap-2">
          <x-heroicon-o-book-open class="h-4 w-4 text-primary-500" />
          {{ __('Panduan Pemasangan di Android') }}
        </h3>

        <ol class="space-y-3 text-xs text-gray-600 dark:text-gray-300">
          <li class="flex items-start gap-2.5">
            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-primary-100 font-bold text-primary-700 dark:bg-primary-900/40 dark:text-primary-300">1</span>
            <span>
              <strong>{{ __('Unduh Berkas') }}:</strong>
              {{ __('Unduh file APK melalui tombol atau scan QR code di atas menggunakan perangkat Android Anda.') }}
            </span>
          </li>

          <li class="flex items-start gap-2.5">
            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-primary-100 font-bold text-primary-700 dark:bg-primary-900/40 dark:text-primary-300">2</span>
            <span>
              <strong>{{ __('Buka File APK') }}:</strong>
              {{ __('Buka notifikasi unduhan atau temukan file di folder Download, lalu ketuk untuk memasang.') }}
            </span>
          </li>

          <li class="flex items-start gap-2.5">
            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-primary-100 font-bold text-primary-700 dark:bg-primary-900/40 dark:text-primary-300">3</span>
            <span>
              <strong>{{ __('Izinkan Sumber Tidak Dikenal') }}:</strong>
              {{ __('Jika muncul peringatan keamanan, buka "Pengaturan / Settings" dan aktifkan "Izinkan dari sumber ini".') }}
            </span>
          </li>

          <li class="flex items-start gap-2.5">
            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-primary-100 font-bold text-primary-700 dark:bg-primary-900/40 dark:text-primary-300">4</span>
            <span>
              <strong>{{ __('Hubungkan Printer') }}:</strong>
              {{ __('Buka aplikasi Lakasir Bridge, hidupkan Bluetooth, lalu pasangkan (pair) printer thermal Anda.') }}
            </span>
          </li>

          <li class="flex items-start gap-2.5">
            <span class="flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-primary-100 font-bold text-primary-700 dark:bg-primary-900/40 dark:text-primary-300">5</span>
            <span>
              <strong>{{ __('Sinkronkan ke POS') }}:</strong>
              {{ __('Gunakan menu') }} <a href="{{ $apk['setupUrl'] }}" target="_blank" class="text-primary-600 hover:underline font-medium">Setup Mobile Bridge</a> {{ __('untuk menghubungkan kasir ke printer secara otomatis.') }}
            </span>
          </li>
        </ol>
      </div>

    </div>

  </div>
</x-filament-panels::page>
