@if (!empty($error))
  <div class="rounded-lg border border-danger-300 bg-danger-50 p-4 text-sm text-danger-700 dark:border-danger-700 dark:bg-danger-950/50 dark:text-danger-300">
    <div class="font-semibold mb-1">Gagal membaca file Excel/CSV</div>
    <div>{{ $error }}</div>
  </div>
@elseif (!empty($analysis))
  <div class="space-y-4 text-sm">
    {{-- Format & Metadata Banner --}}
    <div class="rounded-lg border border-primary-200 bg-primary-50/70 p-3 dark:border-primary-800 dark:bg-primary-950/40">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="font-semibold text-primary-800 dark:text-primary-200">
          {{ $analysis['format'] }}
        </div>
        <span class="inline-flex items-center rounded-full bg-primary-100 px-2.5 py-0.5 text-xs font-medium text-primary-800 dark:bg-primary-900 dark:text-primary-200">
          {{ count($analysis['detected_columns'] ?? []) }} kolom terdeteksi otomatis
        </span>
      </div>
      @if (!empty($analysis['metadata']))
        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-gray-600 dark:text-gray-300">
          @foreach ($analysis['metadata'] as $key => $val)
            <span><strong>{{ $key }}:</strong> {{ $val }}</span>
          @endforeach
        </div>
      @endif
    </div>

    {{-- Summary Metric Cards --}}
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
      <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-900">
        <div class="text-xs text-gray-500 dark:text-gray-400">Total Produk</div>
        <div class="mt-1 text-xl font-bold text-gray-900 dark:text-white">{{ $analysis['total_products'] }}</div>
        <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
          <span class="text-success-600 dark:text-success-400 font-medium">{{ $analysis['new_products'] }} baru</span>
          &bull;
          <span class="text-info-600 dark:text-info-400 font-medium">{{ $analysis['existing_products'] }} sudah ada</span>
        </div>
      </div>

      <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-900">
        <div class="text-xs text-gray-500 dark:text-gray-400">Kategori</div>
        <div class="mt-1 text-xl font-bold text-gray-900 dark:text-white">{{ count($analysis['categories']) }}</div>
        <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
          {{ $analysis['new_categories_count'] }} kategori baru otomatis dibuat
        </div>
      </div>

      <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-900">
        <div class="text-xs text-gray-500 dark:text-gray-400">Mode Stok &amp; Fitur</div>
        <div class="mt-1 text-sm font-semibold text-gray-900 dark:text-white">
          {{ $analysis['non_stock_count'] }} Non-Stok / {{ $analysis['monitored_stock_count'] }} Pantau Stok
        </div>
        <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
          {{ $analysis['favorite_count'] }} favorit &bull; {{ $analysis['with_description_count'] }} deskripsi
          @if (($analysis['with_variants_count'] ?? 0) > 0)
            &bull; {{ $analysis['with_variants_count'] }} varian
          @endif
          @if (($analysis['with_multi_units_count'] ?? 0) > 0)
            &bull; {{ $analysis['with_multi_units_count'] }} multi-satuan
          @endif
        </div>
      </div>

      <div class="rounded-lg border border-gray-200 bg-white p-3 dark:border-gray-700 dark:bg-gray-900">
        <div class="text-xs text-gray-500 dark:text-gray-400">Perbaikan &amp; Catatan</div>
        <div class="mt-1 text-xl font-bold text-gray-900 dark:text-white">{{ count($analysis['auto_fixes']) }}</div>
        <div class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
          auto-perbaikan &bull; {{ count($analysis['zero_price_products']) }} harga Rp 0
        </div>
      </div>
    </div>

    {{-- Categories Breakdown --}}
    @if (!empty($analysis['categories']))
      <div>
        <div class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
          Kategori Terdeteksi
        </div>
        <div class="flex flex-wrap gap-1.5">
          @foreach ($analysis['categories'] as $cat)
            <span class="inline-flex items-center gap-1 rounded-md border px-2 py-0.5 text-xs {{ $cat['is_new'] ? 'border-success-300 bg-success-50 text-success-800 dark:border-success-700 dark:bg-success-950/40 dark:text-success-300' : 'border-gray-200 bg-gray-50 text-gray-700 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-300' }}">
              <span>{{ $cat['name'] }}</span>
              <span class="font-semibold">({{ $cat['count'] }})</span>
              @if ($cat['is_new'])
                <span class="rounded bg-success-600 px-1 text-[10px] text-white">BARU</span>
              @endif
            </span>
          @endforeach
        </div>
      </div>
    @endif

    {{-- Auto-fixes --}}
    @if (!empty($analysis['auto_fixes']))
      <div class="rounded-lg border border-info-300 bg-info-50 p-3 text-xs text-info-800 dark:border-info-800 dark:bg-info-950/40 dark:text-info-200">
        <div class="mb-1 font-semibold">Auto-Perbaikan Pintar ({{ count($analysis['auto_fixes']) }}):</div>
        <ul class="list-disc space-y-0.5 pl-4">
          @foreach (array_slice($analysis['auto_fixes'], 0, 8) as $fix)
            <li>{{ $fix }}</li>
          @endforeach
          @if (count($analysis['auto_fixes']) > 8)
            <li class="italic">...dan {{ count($analysis['auto_fixes']) - 8 }} perbaikan lainnya.</li>
          @endif
        </ul>
      </div>
    @endif

    {{-- Zero-price warning --}}
    @if (!empty($analysis['zero_price_products']))
      <div class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-xs text-warning-800 dark:border-warning-800 dark:bg-warning-950/40 dark:text-warning-200">
        <div class="mb-1 font-semibold">
          Perhatian: {{ count($analysis['zero_price_products']) }} produk memiliki harga jual Rp 0 (kolom harga kosong / "-")
        </div>
        <div class="text-warning-700 dark:text-warning-300">
          {{ collect($analysis['zero_price_products'])->take(8)->map(fn ($p) => $p['name'] . ' (#' . $p['row'] . ')')->implode(', ') }}
          @if (count($analysis['zero_price_products']) > 8)
            , dll.
          @endif
          — Produk tetap diimport dengan harga Rp 0 agar dapat dilengkapi nanti.
        </div>
      </div>
    @endif

    {{-- Preview Table --}}
    @if (!empty($analysis['preview']))
      <div>
        <div class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
          Pratinjau Data ({{ count($analysis['preview']) }} dari {{ $analysis['total_products'] }} produk)
        </div>
        <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
          <table class="w-full text-left text-xs">
            <thead class="bg-gray-50 text-gray-600 dark:bg-gray-800 dark:text-gray-300">
              <tr>
                <th class="px-2.5 py-2">Nama Produk</th>
                <th class="px-2.5 py-2">Kategori</th>
                <th class="px-2.5 py-2">SKU</th>
                <th class="px-2.5 py-2">Satuan</th>
                <th class="px-2.5 py-2 text-right">Harga Jual</th>
                <th class="px-2.5 py-2">Status</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-gray-200 bg-white dark:divide-gray-700 dark:bg-gray-900">
              @foreach ($analysis['preview'] as $item)
                <tr>
                  <td class="px-2.5 py-1.5 font-medium text-gray-900 dark:text-white">
                    {{ $item['name'] }}
                    @if ($item['is_favorite'])
                      <span class="ml-1 rounded bg-amber-100 px-1 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-900/50 dark:text-amber-200">Favorit</span>
                    @endif
                  </td>
                  <td class="px-2.5 py-1.5 text-gray-600 dark:text-gray-300">{{ $item['category'] }}</td>
                  <td class="px-2.5 py-1.5 font-mono text-gray-600 dark:text-gray-300">{{ $item['sku'] ?: '-' }}</td>
                  <td class="px-2.5 py-1.5 text-gray-600 dark:text-gray-300">{{ $item['unit'] }}</td>
                  <td class="px-2.5 py-1.5 text-right font-medium {{ $item['selling_price'] > 0 ? 'text-gray-900 dark:text-white' : 'text-warning-600 dark:text-warning-400' }}">
                    Rp {{ number_format($item['selling_price'], 0, ',', '.') }}
                  </td>
                  <td class="px-2.5 py-1.5">
                    <span class="inline-flex rounded px-1.5 py-0.5 text-[10px] font-medium {{ $item['is_non_stock'] ? 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300' : 'bg-info-100 text-info-700 dark:bg-info-900/40 dark:text-info-300' }}">
                      {{ $item['is_non_stock'] ? 'Non-Stok' : 'Stok' }}
                    </span>
                    @if (!$item['show'])
                      <span class="ml-1 inline-flex rounded bg-danger-100 px-1.5 py-0.5 text-[10px] font-medium text-danger-700 dark:bg-danger-900/40 dark:text-danger-300">
                        Tersembunyi
                      </span>
                    @endif
                  </td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </div>
    @endif
  </div>
@else
  <div class="rounded-lg border border-dashed border-gray-300 bg-gray-50/70 p-4 text-center text-xs text-gray-500 dark:border-gray-700 dark:bg-gray-900/50 dark:text-gray-400">
    Upload file Excel (<strong>.xlsx</strong>, <strong>.xls</strong>) atau <strong>.csv</strong> untuk melihat analisis otomatis, deteksi kolom, perbaikan satuan/harga, dan pratinjau produk sebelum diimport.
  </div>
@endif
