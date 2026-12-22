import AsyncStorage from '@react-native-async-storage/async-storage';

const KEY = 'printerSettings';

/*
 * Two printers, like the dashboard's Settings › Printer › Kitchen tickets:
 *   the bill printer  — bills, invoices, room bills, and tickets too unless the kitchen has its own
 *   the kitchen one   — KOTs and BOTs, when kotPrint is 'own'
 *
 * A phone or tablet has no USB, so each one is Bluetooth or network — and they can be one of each
 * (Bluetooth printer on the counter, the kitchen's over wi-fi). Each keeps its own paper width:
 * the kitchen's roll is often a different size from the one at the till.
 *
 * kotPrint 'same' is the default, so a place with one printer behaves exactly as before.
 */
const DEFAULTS = {
  type: 'network', ip: '', port: '9100', btAddress: '', btName: '', paperWidth: '58',
  kotPrint: 'same',
  kotType: 'network', kotIp: '', kotPort: '9100', kotBtAddress: '', kotBtName: '', kotPaperWidth: '58',
};

export async function getPrinterSettings() {
  try {
    const raw = await AsyncStorage.getItem(KEY);
    if (!raw) return { ...DEFAULTS };
    return { ...DEFAULTS, ...JSON.parse(raw) };
  } catch (e) {
    return { ...DEFAULTS };
  }
}

export async function savePrinterSettings(settings) {
  await AsyncStorage.setItem(KEY, JSON.stringify(settings));
}

/**
 * Which printer a document belongs on. Pass <Receipt>'s `type` ('bill' | 'kot'); a bar ticket
 * ('bot') goes with the kitchen's. Everything else — bills, room bills — is the bill printer.
 */
export function slotForDoc(type) {
  return type === 'kot' || type === 'bot' ? 'kot' : 'bill';
}

/**
 * The one printer that slot prints on, flattened to { type, ip, port, btAddress, btName, paperWidth }.
 * With kotPrint 'same' every document resolves to the bill printer, which is what a place with one
 * printer has. Switched to 'own' this returns the kitchen's even before it is filled in — that is
 * what the setup sheet in BillPreviewModal then edits.
 */
export function printerForSlot(settings, slot) {
  const s = { ...DEFAULTS, ...(settings || {}) };
  if (slot === 'kot' && s.kotPrint === 'own') {
    return {
      slot: 'kot',
      type: s.kotType || 'network',
      ip: s.kotIp || '',
      port: s.kotPort || '9100',
      btAddress: s.kotBtAddress || '',
      btName: s.kotBtName || '',
      paperWidth: s.kotPaperWidth || '58',
    };
  }
  return {
    slot: 'bill',
    type: s.type || 'network',
    ip: s.ip || '',
    port: s.port || '9100',
    btAddress: s.btAddress || '',
    btName: s.btName || '',
    paperWidth: s.paperWidth || '58',
  };
}

/** Folds one printer's config back into the whole settings object, leaving the other one alone. */
export function withPrinter(settings, slot, cfg) {
  const s = { ...DEFAULTS, ...(settings || {}) };
  if (slot === 'kot') {
    return { ...s, kotType: cfg.type, kotIp: cfg.ip, kotPort: cfg.port, kotBtAddress: cfg.btAddress, kotBtName: cfg.btName, kotPaperWidth: cfg.paperWidth };
  }
  return { ...s, type: cfg.type, ip: cfg.ip, port: cfg.port, btAddress: cfg.btAddress, btName: cfg.btName, paperWidth: cfg.paperWidth };
}

/** True when this printer has enough set on it to print at all. */
export function printerConfigured(cfg) {
  return cfg ? (cfg.type === 'bluetooth' ? !!cfg.btAddress : !!String(cfg.ip || '').trim()) : false;
}
