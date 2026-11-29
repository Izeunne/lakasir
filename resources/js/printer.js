class Printer {
  constructor(printerId, paperWidth = '58mm', driver = null) {
    this.commands = '';
    this.paperWidth = paperWidth;
    this.lineWidth = paperWidth === '80mm' ? 48 : 32;
    this.printerId = printerId;
    this.driver = driver;
  }

  async print(targetPrinter = 'kasir') {
    const commands = this.getCommands();
    console.log('Mengirim perintah cetak ESC/POS...');

    // 0. VIRTUAL / SIMULATOR MODE:
    const currentPrinter = typeof getPrinter === 'function' ? getPrinter() : null;
    const isVirtual = String(this.driver || '').toLowerCase() === 'virtual' ||
                      String(this.printerId || '').toLowerCase().startsWith('virtual') ||
                      String(targetPrinter || '').toLowerCase().startsWith('virtual') ||
                      (currentPrinter && !(currentPrinter instanceof Error) && currentPrinter.driver === 'virtual');

    if (isVirtual) {
      console.log('Mencetak ke Virtual Thermal Simulator (' + targetPrinter + ')...');
      this.renderVirtualReceipt(commands, targetPrinter);
      this.clearCommands();
      if (typeof FilamentNotification !== 'undefined') {
        new FilamentNotification()
          .title('Simulasi Cetak Struk (' + this.paperWidth + ')')
          .body('Struk berhasil ditampilkan pada Virtual Printer Simulator.')
          .success()
          .send();
      }
      return true;
    }

    // 1. DUAL-MODE / HYBRID: Jika berjalan di dalam aplikasi Android Lakasir (WebView)
    if (window.LakasirBridge && typeof window.LakasirBridge.printRaw === 'function') {
      try {
        const bytes = new Uint8Array(commands.length);
        for (let i = 0; i < commands.length; i++) {
          bytes[i] = commands.charCodeAt(i) & 0xff;
        }
        let binary = '';
        for (let i = 0; i < bytes.byteLength; i++) {
          binary += String.fromCharCode(bytes[i]);
        }
        const base64 = window.btoa(binary);

        const result = window.LakasirBridge.printRaw(base64, targetPrinter);
        if (result === 'SUCCESS') {
          console.log('Struk berhasil dicetak langsung via LakasirBridge Android');
          this.clearCommands();
          return true;
        } else {
          console.error('LakasirBridge error:', result);
          if (typeof FilamentNotification !== 'undefined') {
            new FilamentNotification()
              .title('Gagal cetak via Android Bridge: ' + result)
              .danger()
              .send();
          }
          return false;
        }
      } catch (err) {
        console.error('Error saat cetak via LakasirBridge:', err);
      }
    }

    // 2. DIRECT LAN / TCP RELAY (saat dibuka di browser biasa tanpa Android WebView):
    const driverLower = String(this.driver || '').toLowerCase();
    const targetStr = String(targetPrinter || this.printerId || '');
    const isLanPrinter = driverLower === 'lan' || driverLower === 'network' || /^\d{1,3}(\.\d{1,3}){3}:\d+$/.test(targetStr);

    if (isLanPrinter) {
      try {
        const bytes = new Uint8Array(commands.length);
        for (let i = 0; i < commands.length; i++) {
          bytes[i] = commands.charCodeAt(i) & 0xff;
        }
        let binary = '';
        for (let i = 0; i < bytes.byteLength; i++) {
          binary += String.fromCharCode(bytes[i]);
        }
        const base64 = window.btoa(binary);
        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

        const res = await fetch('/member/printer/lan-relay', {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'Accept': 'application/json',
            'X-CSRF-TOKEN': csrf,
          },
          body: JSON.stringify({
            target: targetStr,
            raw_base64: base64,
          }),
        });

        const json = await res.json().catch(() => ({}));
        if (res.ok && json.success) {
          console.log(`Struk berhasil dikirim langsung ke Printer LAN (${json.host}:${json.port}, ${json.bytes_sent} bytes)`);
          this.clearCommands();
          return true;
        } else {
          console.warn('LAN relay gagal, fallback ke antrean Print Bridge:', json.message || res.status);
          if (typeof FilamentNotification !== 'undefined') {
            new FilamentNotification()
              .title('Koneksi Printer LAN Gagal')
              .body(json.message || 'Tidak dapat menghubungi IP/Port printer LAN.')
              .danger()
              .send();
          }
          this.clearCommands();
          return false;
        }
      } catch (lanErr) {
        console.error('Error LAN relay:', lanErr);
      }
    }

    // 3. BRIDGE QUEUE (Bluetooth / Mobile saat diakses di browser biasa):
    const isBridgeBtOrMobile = ['bluetooth', 'mobile'].includes(driverLower) ||
      (!this.driver && typeof this.printerId === 'string' && isNaN(Number(this.printerId)));
    if (isBridgeBtOrMobile) {
      console.log('Job cetak dikirim melalui antrean Print Bridge server untuk printer:', targetPrinter);
      this.clearCommands();
      return true;
    }

    // 3. FALLBACK: WebUSB jika dibuka di Chrome Desktop/Laptop
    try {
      if (!navigator.usb) {
        console.warn('WebUSB tidak didukung di browser ini.');
        if (typeof FilamentNotification !== 'undefined') {
          new FilamentNotification()
            .title('Perangkat/browser tidak mendukung cetak USB. Silakan gunakan Aplikasi Android Mataverse.')
            .danger()
            .send();
        }
        return false;
      }

      const devices = await navigator.usb.getDevices();
      const device = devices.find(device => device.vendorId === this.printerId);
      if (device) {
        await device.open();
        await device.selectConfiguration(1);
        await device.claimInterface(0);

        const encoder = new TextEncoder();
        const data = encoder.encode(commands);
        const endpoint = device.configuration.interfaces[0].alternate.endpoints.filter(endpoint => endpoint.direction === 'out')[0]
        await device.transferOut(endpoint.endpointNumber, data);
        await device.close();
        console.log('Data sent to printer via WebUSB');
        this.clearCommands();
        return true;
      } else {
        console.log('No USB device with the specified vendor ID found');
        if (typeof FilamentNotification !== 'undefined') {
          new FilamentNotification()
            .title('You should choose the printer first in printer setting')
            .danger()
            .actions([
              new FilamentNotificationAction('Setting')
                .icon('heroicon-o-cog-6-tooth')
                .button()
                .url('/member/printer'),
            ])
            .send()
        }
        return false;
      }
    } catch (e) {
      console.error(e);
      return false;
    }
  }

  addCommand(command) {
    this.commands += command;
  }

  font(font) {
    const fonts = {
      'a': '\x1b\x4d\x00', // Font A
      'b': '\x1b\x4d\x01'  // Font B
    };
    this.addCommand(fonts[font]);
    return this;
  }

  align(align) {
    const alignments = {
      'left': '\x1b\x61\x00',
      'center': '\x1b\x61\x01',
      'right': '\x1b\x61\x02'
    };
    this.addCommand(alignments[align]);
    return this;
  }

  style(style) {
    const styles = {
      'bold': '\x1b\x45\x01',
      'underline': '\x1b\x2d\x01',
      'normal': '\x1b\x45\x00' + '\x1b\x2d\x00'
    };
    this.addCommand(styles[style ?? 'normal']);
    return this;
  }

  size(width, height) {
    const w = Number(width || 0);
    const h = height !== undefined ? Number(height || 0) : w;
    this.addCommand('\x1d\x21' + String.fromCharCode((w << 4) | h));
    return this;
  }

  tall(enable = true) {
    // GS ! 0x01 = Lebar normal (32/48 karakter utuh), Tinggi 2x lipat (mudah dibaca petugas dapur/bar)
    this.addCommand(enable ? '\x1d\x21\x01' : '\x1d\x21\x00');
    return this;
  }

  feed(lines = 1) {
    const count = Math.max(1, parseInt(lines || 1, 10));
    this.addCommand('\n'.repeat(count));
    return this;
  }

  text(text) {
    this.addCommand(text + '\n');
    return this;
  }

  barcode(code, type) {
    const types = {
      'EAN8': '\x1d\x6b\x02'
    };
    this.addCommand(types[type] + code + '\x00');
    return this;
  }

  table(data) {
    let row = '';
    const items = data.map(text => String(text ?? ''));
    const totalTextLength = items.reduce((sum, text) => sum + text.length, 0);

    const padCount = Math.max(1, this.lineWidth - totalTextLength);
    items.forEach((text, index) => {
      row += text;
      if (index < items.length - 1) {
        row += ' '.repeat(padCount);
      }
    });

    this.addCommand(row.trim() + '\x0A');
    return this;
  }

  tableCustom(data) {
    const items = data.map(cell => ({
      style: cell.style,
      text: String(cell.text ?? ''),
    }));
    const totalTextLength = items.reduce((sum, cell) => sum + cell.text.length, 0);

    const padCount = Math.max(1, this.lineWidth - totalTextLength);
    let row = '';

    items.forEach((cell, index) => {
      let style = cell.style === 'B' ? '\x1b\x45\x01' : '\x1b\x45\x00';

      row += style + cell.text;
      if (index < items.length - 1) {
        row += ' '.repeat(padCount);
      }
    });

    this.addCommand(row.trim() + '\x0A');
    return this;
  }

  newLine(line = 1) {
    for (let i = 0; i < line; i++) {
      this.text('\n');
    }

    return this;
  }

  cut(extraFeed = 0) {
    const totalFeed = Math.max(3, 3 + parseInt(extraFeed || 0, 10));
    this.addCommand('\n'.repeat(totalFeed) + '\x1d\x56\x00');
    return this;
  }

  getCommands() {
    return this.commands;
  }

  clearCommands() {
    this.commands = '';
  }

  renderVirtualReceipt(rawCommands, targetLabel = 'kasir') {
    const parsedLines = this.parseEscPos(rawCommands);

    const is80mm = this.paperWidth === '80mm';
    const paperWidthPx = is80mm ? '380px' : '290px';
    const fontSize = is80mm ? '12.5px' : '11.5px';
    const charCols = is80mm ? 48 : 32;

    let receiptContentHtml = '';
    let plainText = '';

    parsedLines.forEach(item => {
      plainText += item.rawText + '\n';

      if (item.isDivider) {
        receiptContentHtml += `
          <div style="border-top: 1px dashed #64748b; margin: 6px 0;"></div>
        `;
        return;
      }

      if (!item.text.trim()) {
        receiptContentHtml += `<div style="height: 11px;"></div>`;
        return;
      }

      const textAlign = item.align;
      const fontWeight = item.bold || item.doubleSize ? 'bold' : 'normal';
      const itemFontSize = item.doubleSize ? (is80mm ? '16px' : '14px') : (item.tall ? (is80mm ? '13.5px' : '12.5px') : fontSize);
      const letterSpacing = item.doubleSize ? '0.5px' : 'normal';
      const textTransform = item.doubleSize ? 'uppercase' : 'none';
      const lineHeight = item.tall ? '1.65' : '1.35';
      const transformStyle = item.tall ? 'transform: scaleY(1.18); transform-origin: left center; margin: 2px 0;' : '';

      receiptContentHtml += `
        <div style="
          text-align: ${textAlign};
          font-weight: ${fontWeight};
          font-size: ${itemFontSize};
          letter-spacing: ${letterSpacing};
          text-transform: ${textTransform};
          line-height: ${lineHeight};
          ${transformStyle}
          word-break: break-word;
          white-space: pre-wrap;
          font-family: 'Courier New', Courier, 'Lucida Console', monospace;
          color: #0f172a;
        ">${this.escapeHtml(item.text)}</div>
      `;
    });

    if (!Array.isArray(window._virtualPrintHistory)) {
      window._virtualPrintHistory = [];
    }

    const now = new Date();
    const timeStr = now.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    const cleanStation = String(targetLabel || this.printerId || 'Struk')
      .replace(/^virtual_/i, '')
      .replace(/_/g, ' ')
      .toUpperCase();

    window._virtualPrintHistory.push({
      station: cleanStation,
      paperWidth: this.paperWidth,
      paperWidthPx: paperWidthPx,
      is80mm: is80mm,
      charCols: charCols,
      html: receiptContentHtml,
      plainText: plainText,
      time: timeStr,
    });

    if (window._virtualPrintHistory.length > 20) {
      window._virtualPrintHistory.shift();
    }

    window._virtualPrintActiveIndex = window._virtualPrintHistory.length - 1;
    window.openVirtualReceiptSimulator(window._virtualPrintActiveIndex);
  }

  parseEscPos(commands) {
    const lines = (commands || '').split(/\r?\n|\x0A/);
    const parsed = [];

    let currentAlign = 'left';
    let isBold = false;
    let isDoubleSize = false;
    let isTall = false;

    lines.forEach(rawLine => {
      let line = rawLine;

      if (line.includes('\x1b\x61\x01')) {
        currentAlign = 'center';
      } else if (line.includes('\x1b\x61\x02')) {
        currentAlign = 'right';
      } else if (line.includes('\x1b\x61\x00')) {
        currentAlign = 'left';
      }

      if (line.includes('\x1d\x21\x01')) {
        isTall = true;
        isDoubleSize = false;
      } else if (line.includes('\x1d\x21\x00')) {
        isDoubleSize = false;
        isTall = false;
      } else if (line.includes('\x1d\x21')) {
        isDoubleSize = true;
        isTall = false;
      }

      if (line.includes('\x1b\x45\x01')) {
        isBold = true;
      } else if (line.includes('\x1b\x45\x00')) {
        isBold = false;
      }

      let cleanText = line
        .replace(/\x1b[\x00-\x7f][\x00-\x7f]?/g, '')
        .replace(/\x1d[\x00-\x7f][\x00-\x7f]?/g, '')
        .replace(/[\x00-\x09\x0b-\x1f\x7f]/g, '');

      const isDivider = /^[-=]{15,}$/.test(cleanText.trim());

      parsed.push({
        text: cleanText,
        rawText: cleanText,
        align: currentAlign,
        bold: isBold,
        doubleSize: isDoubleSize,
        tall: isTall,
        isDivider: isDivider,
      });

      if (line.includes('\x1d\x21\x00')) {
        isDoubleSize = false;
        isTall = false;
      }
    });

    return parsed;
  }

  escapeHtml(str) {
    return (str || '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }
}

// Global Virtual Printer Helpers
window.openVirtualReceiptSimulator = function(index) {
  const history = Array.isArray(window._virtualPrintHistory) ? window._virtualPrintHistory : [];
  if (history.length === 0) return;

  const activeIdx = (typeof index === 'number' && index >= 0 && index < history.length)
    ? index
    : history.length - 1;
  window._virtualPrintActiveIndex = activeIdx;

  const current = history[activeIdx];
  window._lastVirtualReceiptText = current.plainText;

  let modal = document.getElementById('lakasir-virtual-printer-modal');
  if (!modal) {
    modal = document.createElement('div');
    modal.id = 'lakasir-virtual-printer-modal';
    document.body.appendChild(modal);
  }

  let tabsHtml = '';
  if (history.length > 1) {
    const tabItems = history.map((slip, idx) => {
      const isActive = idx === activeIdx;
      return `
        <button type="button" onclick="window.openVirtualReceiptSimulator(${idx});" style="
          background: ${isActive ? '#0f172a' : '#ffffff'};
          color: ${isActive ? '#ffffff' : '#334155'};
          border: 1px solid ${isActive ? '#0f172a' : '#cbd5e1'};
          padding: 5px 10px;
          border-radius: 9999px;
          font-size: 11px;
          font-weight: 600;
          cursor: pointer;
          white-space: nowrap;
        ">
          #${idx + 1} ${slip.station} (${slip.time})
        </button>
      `;
    }).join('');

    tabsHtml = `
      <div style="
        background: #f1f5f9;
        border-bottom: 1px solid #e2e8f0;
        padding: 8px 14px;
        display: flex;
        align-items: center;
        gap: 6px;
        overflow-x: auto;
      ">
        ${tabItems}
      </div>
    `;
  }

  modal.innerHTML = `
    <div style="
      position: fixed;
      inset: 0;
      z-index: 99999;
      display: flex;
      align-items: center;
      justify-content: center;
      background: rgba(15, 23, 42, 0.75);
      backdrop-filter: blur(4px);
      padding: 16px;
      overflow-y: auto;
    " onclick="if(event.target === this) window.closeVirtualReceiptSimulator();">
      <div style="
        background: #ffffff;
        border-radius: 16px;
        box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.4);
        width: 100%;
        max-width: ${current.is80mm ? '500px' : '420px'};
        max-height: 90vh;
        display: flex;
        flex-direction: column;
        overflow: hidden;
      ">
        <!-- Header Modal -->
        <div style="
          background: #f8fafc;
          border-bottom: 1px solid #e2e8f0;
          padding: 12px 18px;
          display: flex;
          align-items: center;
          justify-content: space-between;
        ">
          <div style="display: flex; align-items: center; gap: 8px;">
            <span style="font-size: 20px;">🖨️</span>
            <div>
              <div style="font-size: 14px; font-weight: 700; color: #0f172a;">
                Virtual Thermal Simulator — ${current.station}
              </div>
              <div style="font-size: 11px; color: #64748b; display: flex; align-items: center; gap: 6px;">
                <span style="display: inline-block; width: 7px; height: 7px; border-radius: 50%; background: #10b981;"></span>
                <span>Kertas ${current.paperWidth} (${current.charCols} karakter/baris) • ${history.length} struk tercetak</span>
              </div>
            </div>
          </div>
          <button type="button" onclick="window.closeVirtualReceiptSimulator();" style="
            background: #e2e8f0;
            border: none;
            color: #475569;
            width: 28px;
            height: 28px;
            border-radius: 50%;
            cursor: pointer;
            font-size: 16px;
            line-height: 1;
            display: flex;
            align-items: center;
            justify-content: center;
          ">&times;</button>
        </div>

        ${tabsHtml}

        <!-- Body Scrollable with Realistic Thermal Paper -->
        <div style="
          padding: 20px 16px;
          background: #f1f5f9;
          overflow-y: auto;
          display: flex;
          justify-content: center;
          flex: 1;
        ">
          <div id="virtualReceiptPaper" style="
            background: #ffffff;
            width: ${current.paperWidthPx};
            box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -2px rgba(0, 0, 0, 0.1);
            padding: 24px 14px 28px 14px;
            position: relative;
            font-family: 'Courier New', Courier, 'Lucida Console', monospace;
            border-top: 3px dashed #94a3b8;
            border-bottom: 3px dashed #94a3b8;
          ">
            ${current.html}
          </div>
        </div>

        <!-- Footer Actions -->
        <div style="
          background: #ffffff;
          border-top: 1px solid #e2e8f0;
          padding: 12px 16px;
          display: flex;
          flex-wrap: wrap;
          gap: 8px;
          justify-content: space-between;
        ">
          <div style="display: flex; gap: 6px;">
            <button type="button" onclick="window.copyVirtualReceiptText();" style="
              background: #f1f5f9;
              border: 1px solid #cbd5e1;
              color: #334155;
              padding: 8px 12px;
              border-radius: 8px;
              font-size: 12px;
              font-weight: 600;
              cursor: pointer;
            ">
              📋 Salin Teks
            </button>
            <button type="button" onclick="window.printVirtualReceiptPaper();" style="
              background: #0284c7;
              border: none;
              color: #ffffff;
              padding: 8px 12px;
              border-radius: 8px;
              font-size: 12px;
              font-weight: 600;
              cursor: pointer;
            ">
              🖨️ Cetak / PDF
            </button>
          </div>
          <div style="display: flex; gap: 6px;">
            ${history.length > 1 ? `<button type="button" onclick="window.clearVirtualReceiptHistory();" style="
              background: #fee2e2;
              border: none;
              color: #b91c1c;
              padding: 8px 10px;
              border-radius: 8px;
              font-size: 12px;
              font-weight: 600;
              cursor: pointer;
            ">Bersihkan</button>` : ''}
            <button type="button" onclick="window.closeVirtualReceiptSimulator();" style="
              background: #e2e8f0;
              border: none;
              color: #1e293b;
              padding: 8px 14px;
              border-radius: 8px;
              font-size: 12px;
              font-weight: 600;
              cursor: pointer;
            ">
              Tutup
            </button>
          </div>
        </div>
      </div>
    </div>
  `;
};

window.clearVirtualReceiptHistory = function() {
  window._virtualPrintHistory = [];
  const modal = document.getElementById('lakasir-virtual-printer-modal');
  if (modal) {
    modal.innerHTML = '';
  }
};

window.closeVirtualReceiptSimulator = function() {
  const modal = document.getElementById('lakasir-virtual-printer-modal');
  if (!modal) return;

  const count = Array.isArray(window._virtualPrintHistory) ? window._virtualPrintHistory.length : 0;
  if (count > 0) {
    modal.innerHTML = `
      <button type="button" onclick="window.openVirtualReceiptSimulator();" style="
        position: fixed;
        bottom: 18px;
        right: 18px;
        z-index: 99990;
        background: #0f172a;
        color: #ffffff;
        border: 1px solid #334155;
        border-radius: 9999px;
        padding: 8px 14px;
        font-size: 12px;
        font-weight: 600;
        box-shadow: 0 10px 15px -3px rgba(0,0,0,0.3);
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
      ">
        <span>🖨️</span>
        <span>Riwayat Struk Virtual (${count})</span>
      </button>
    `;
  } else {
    modal.innerHTML = '';
  }
};

window.copyVirtualReceiptText = function() {
  if (navigator.clipboard && window._lastVirtualReceiptText) {
    navigator.clipboard.writeText(window._lastVirtualReceiptText);
    if (typeof FilamentNotification !== 'undefined') {
      new FilamentNotification()
        .title('Teks Struk Disalin')
        .body('Teks struk berhasil disalin ke clipboard.')
        .success()
        .send();
    }
  }
};

window.printVirtualReceiptPaper = function() {
  const paper = document.getElementById('virtualReceiptPaper');
  if (!paper) return;

  const printWindow = window.open('', '_blank', 'width=450,height=600');
  if (!printWindow) return;

  printWindow.document.write(`
    <!DOCTYPE html>
    <html>
      <head>
        <title>Cetak Struk Virtual</title>
        <style>
          @page { margin: 4mm; }
          body {
            margin: 0;
            padding: 10px;
            font-family: 'Courier New', Courier, monospace;
            background: #fff;
            color: #000;
          }
        </style>
      </head>
      <body>
        ${paper.innerHTML}
      </body>
    </html>
  `);
  printWindow.document.close();
  printWindow.focus();
  setTimeout(() => {
    printWindow.print();
    printWindow.close();
  }, 300);
};

// Hilangkan redundansi angka qty di depan nama menu pada struk kasir (misal "2x Nasi Goreng" -> "Nasi Goreng")
window.stripLeadingQty = function(name) {
  return String(name || '').replace(/^\s*\d+(?:[.,]\d+)?\s*[xX]\s+/, '').trim();
};

// Format tanggal ringkas khas nota dapur: "25 Nov 26 10:44"
window.formatCheckerDateTime = function(input) {
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
  let d = input instanceof Date ? input : null;

  if (!d && typeof input === 'string' && input.trim()) {
    const raw = input.trim();
    // Coba format dd/mm/yyyy HH:mm
    const dmy = raw.match(/^(\d{1,2})\/(\d{1,2})\/(\d{2,4})\s+(\d{1,2}):(\d{2})/);
    if (dmy) {
      const yr = dmy[3].length === 2 ? Number('20' + dmy[3]) : Number(dmy[3]);
      d = new Date(yr, Number(dmy[2]) - 1, Number(dmy[1]), Number(dmy[4]), Number(dmy[5]));
    } else {
      const parsed = new Date(raw.replace(' ', 'T'));
      if (!isNaN(parsed.getTime())) d = parsed;
    }
  }

  if (!d || isNaN(d.getTime())) d = new Date();
  const dd = String(d.getDate()).padStart(2, '0');
  const mmm = months[d.getMonth()];
  const yy = String(d.getFullYear()).slice(-2);
  const hh = String(d.getHours()).padStart(2, '0');
  const min = String(d.getMinutes()).padStart(2, '0');
  return `${dd} ${mmm} ${yy} ${hh}:${min}`;
};

// Builder standar Nota Checker Petugas (Dapur / Bar / Minuman) — lega, huruf tinggi, panjang proporsional
window.buildStationCheckerTicket = function(printerAction, opts) {
  const paperWidth = opts.paperWidth || '58mm';
  const dividerLine = paperWidth === '80mm'
    ? '------------------------------------------------'
    : '--------------------------------';

  let cleanTitle = String(opts.stationName || 'DAPUR')
    .replace(/^virtual\s+printer\s+/i, '')
    .replace(/^virtual\s+/i, '')
    .replace(/\s*\/\s*checker$/i, '')
    .trim()
    .toUpperCase();
  if (!cleanTitle) cleanTitle = 'DAPUR';

  // Margin atas agar tidak mepet pisau pemotong / penjepit bon dapur
  printerAction.feed(2)
    .align('center')
    .tall(true)
    .style('bold')
    .text(cleanTitle)
    .style('normal');

  if (opts.badge) {
    printerAction.text('(' + String(opts.badge).toUpperCase() + ')');
  }

  if (opts.header) {
    printerAction.tall(false).text(opts.header).tall(true);
  }

  printerAction.feed(1).align('left');

  const formatMeta = (label, value) => `${label.padEnd(12, ' ')}: ${value}`;
  const cashierUpper = String(opts.cashierName || 'KASIR').toUpperCase();
  const orderTypeLabel = (opts.orderType && opts.orderType !== '-') ? opts.orderType : 'Lainnya';

  printerAction.text(formatMeta('No Nota', opts.orderNumber || '-')).feed(1);
  printerAction.text(formatMeta('Waktu', window.formatCheckerDateTime(opts.orderTime))).feed(1);
  printerAction.text(formatMeta('Order', cashierUpper)).feed(1);
  printerAction.text(formatMeta('Jenis Order', orderTypeLabel)).feed(1);

  if (opts.tableNumber) {
    printerAction.text(formatMeta('Meja', String(opts.tableNumber))).feed(1);
  }

  // Pemisah ganda khas checker dapur
  printerAction.tall(false)
    .style('normal')
    .align('left')
    .text(dividerLine)
    .align('center')
    .text('------')
    .feed(1)
    .align('left');

  // Daftar menu huruf tinggi & berjarak antar baris
  const items = Array.isArray(opts.items) ? opts.items : [];
  items.forEach(item => {
    const rawQty = Number(item.qty || 1);
    const qtyStr = Number.isInteger(rawQty) ? String(rawQty) : String(rawQty);
    const prefix = item.isAdditional ? '[TAMBAHAN] ' : '';
    const itemName = window.stripLeadingQty(item.name || '').toUpperCase();

    printerAction.tall(true)
      .style('bold')
      .text(`${prefix}${qtyStr} ${itemName}`)
      .style('normal');

    if (Array.isArray(item.variations) && item.variations.length > 0) {
      item.variations.forEach(v => {
        const vLabel = v.variation_name ? `${v.variation_name}: ${v.option_name}` : String(v);
        printerAction.text(`  - ${vLabel}`);
      });
    }

    if (item.note) {
      printerAction.text(`  * ${item.note}`);
    }

    printerAction.feed(1);
  });

  // Pemisah penutup + timestamp cetak & nama petugas
  printerAction.tall(false)
    .style('normal')
    .align('left')
    .text(dividerLine)
    .align('center')
    .text('------')
    .feed(1)
    .text(window.formatCheckerDateTime(new Date()))
    .text('dicetak: ' + cashierUpper);

  if (opts.footer && !/^[-=\s]*.*checker.*[-=\s]*$/i.test(String(opts.footer))) {
    printerAction.text(opts.footer);
  }

  return printerAction;
};


