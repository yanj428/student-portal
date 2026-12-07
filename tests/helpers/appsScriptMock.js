// Just enough of Google Apps Script (Drive, Sheets, UrlFetch, properties,
// triggers, mail) to run scripts/google-drive-backup.gs in Node against a
// real portal, so the script is tested before anyone pastes it into Google.
// UrlFetchApp is synchronous in Apps Script, so requests here run in a child
// process; the portal must therefore be running in another process too.
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const { execFileSync } = require('child_process');

const FETCH_CHILD = `
let input = '';
process.stdin.on('data', (c) => (input += c));
process.stdin.on('end', async () => {
  const req = JSON.parse(input);
  const res = await fetch(req.url, { method: req.method, headers: req.headers, body: req.body, redirect: 'manual' });
  const body = Buffer.from(await res.arrayBuffer());
  process.stdout.write(JSON.stringify({ status: res.status, headers: Object.fromEntries(res.headers), body: body.toString('base64') }));
});`;

class Blob {
  constructor(bytes, contentType = 'application/octet-stream', name = '') {
    this.bytes = Buffer.from(bytes);
    this.contentType = contentType;
    this.name = name;
  }
  getBytes() { return this.bytes; }
  getDataAsString() { return this.bytes.toString('utf8'); }
  getName() { return this.name; }
  setName(name) { this.name = name; return this; }
  getContentType() { return this.contentType; }
  setContentType(type) { this.contentType = type; return this; }
}

function iterator(list) {
  let i = 0;
  return { hasNext: () => i < list.length, next: () => list[i++] };
}

function createGoogle({ userEmail = 'stuco@kpis.ac.th' } = {}) {
  const items = new Map(); // id -> { id, kind, name, parent, trashed, created, blob, spreadsheet }
  let nextId = 1;
  const newItem = (fields) => {
    const item = { id: `id${nextId++}`, trashed: false, created: new Date(), parent: 'root', ...fields };
    items.set(item.id, item);
    return item;
  };
  const props = new Map();
  const triggers = [];
  const mail = [];
  const logs = [];
  const fetches = [];
  const service = { url: null }; // set .url to pretend the script is published as a web app

  const folderApi = (item) => ({
    getId: () => item.id,
    getName: () => item.name,
    getUrl: () => `https://drive.google.com/drive/folders/${item.id}`,
    isTrashed: () => item.trashed,
    setTrashed: (v) => { item.trashed = v; },
    createFolder: (name) => folderApi(newItem({ kind: 'folder', name, parent: item.id })),
    createFile: (blobOrName, text, mime) => {
      const blob = blobOrName instanceof Blob ? blobOrName : new Blob(Buffer.from(text), mime, blobOrName);
      return fileApi(newItem({ kind: 'file', name: blob.name, parent: item.id, blob: new Blob(blob.bytes, blob.contentType, blob.name) }));
    },
    getFiles: () => iterator(children(item.id, 'file').map(fileApi)),
    getFilesByName: (name) => iterator(children(item.id, 'file').filter((f) => f.name === name).map(fileApi)),
  });
  const fileApi = (item) => ({
    getId: () => item.id,
    getName: () => item.name,
    isTrashed: () => item.trashed,
    setTrashed: (v) => { item.trashed = v; },
    getDateCreated: () => item.created,
    getBlob: () => item.blob,
    setContent: (text) => { item.blob = new Blob(Buffer.from(text), 'text/plain', item.name); },
    moveTo: (folder) => { item.parent = folder.getId(); },
  });
  const children = (parent, kind) => [...items.values()].filter((i) => i.parent === parent && i.kind === kind && !i.trashed);
  const get = (id, kind) => {
    const item = items.get(id);
    if (!item || (kind && item.kind !== kind)) throw new Error(`No item with the given ID could be found: ${id}`);
    return item;
  };

  const DriveApp = {
    createFolder: (name) => folderApi(newItem({ kind: 'folder', name })),
    getFolderById: (id) => folderApi(get(id, 'folder')),
    getFileById: (id) => fileApi(get(id)),
  };

  // Sheets: cells keyed "row,col", each { value, rich } where rich is
  // { text, links: [{ start, end, url }] }.
  function sheetApi(state) {
    const range = (r, c, nr = 1, nc = 1) => ({
      setValues(values) {
        if (values.length !== nr || values.some((row) => row.length !== nc)) throw new Error('The number of rows or columns does not match the range.');
        values.forEach((row, i) => row.forEach((v, j) => {
          state.cells.set(`${r + i},${c + j}`, { value: v, formula: typeof v === 'string' && v.startsWith('=') });
        }));
        return this;
      },
      setRichTextValues(values) {
        values.forEach((row, i) => row.forEach((rich, j) => state.cells.set(`${r + i},${c + j}`, { value: rich.text, rich })));
        return this;
      },
      setFontWeight() { return this; },
      setWrapStrategy() { return this; },
    });
    const api = {
      getName: () => state.name,
      setName: (name) => { state.name = name; return api; },
      clear: () => { state.cells.clear(); return api; },
      getRange: range,
      getProtections: () => state.protections,
      protect: () => { const p = { warningOnly: false, setWarningOnly(v) { p.warningOnly = v; return p; } }; state.protections.push(p); return p; },
      setFrozenRows: () => api,
      setColumnWidth: () => api,
      // Test helper: the sheet as rows of plain values.
      dump: () => {
        let rows = 0, cols = 0;
        for (const key of state.cells.keys()) {
          const [r, c] = key.split(',').map(Number);
          rows = Math.max(rows, r);
          cols = Math.max(cols, c);
        }
        return Array.from({ length: rows }, (_, r) => Array.from({ length: cols }, (_, c) => state.cells.get(`${r + 1},${c + 1}`) || { value: '' }));
      },
    };
    return api;
  }
  function spreadsheetApi(item) {
    const s = item.spreadsheet;
    const api = {
      getId: () => item.id,
      getUrl: () => `https://docs.google.com/spreadsheets/d/${item.id}/edit`,
      getSheets: () => s.sheets.map((st) => st.api),
      getSheetByName: (name) => (s.sheets.find((st) => st.name === name) || {}).api || null,
      insertSheet: (name, position) => {
        const st = { name, cells: new Map(), protections: [] };
        st.api = sheetApi(st);
        s.sheets.splice(position ?? s.sheets.length, 0, st);
        return st.api;
      },
    };
    return api;
  }
  const SpreadsheetApp = {
    ProtectionType: { SHEET: 'SHEET' },
    WrapStrategy: { CLIP: 'CLIP' },
    create: (name) => {
      const first = { name: 'Sheet1', cells: new Map(), protections: [] };
      first.api = sheetApi(first);
      return spreadsheetApi(newItem({ kind: 'file', name, spreadsheet: { sheets: [first] } }));
    },
    openById: (id) => spreadsheetApi(get(id, 'file')),
    newRichTextValue: () => {
      const rich = { text: '', links: [] };
      const builder = {
        setText: (t) => { rich.text = t; return builder; },
        setLinkUrl: (start, end, url) => {
          if (start < 0 || end > rich.text.length || start >= end) throw new Error('Link range out of bounds');
          rich.links.push({ start, end, url });
          return builder;
        },
        build: () => rich,
      };
      return builder;
    },
  };

  const UrlFetchApp = {
    fetch(url, options = {}) {
      const req = { url, method: (options.method || 'get').toUpperCase(), headers: { ...(options.headers || {}) } };
      if (options.payload !== undefined) {
        req.body = options.payload;
        if (options.contentType) req.headers['Content-Type'] = options.contentType;
      }
      fetches.push(`${req.method} ${url.replace(/^https?:\/\/[^/]+/, '')}`);
      const out = JSON.parse(execFileSync(process.execPath, ['-e', FETCH_CHILD], { input: JSON.stringify(req), maxBuffer: 200 * 1024 * 1024 }).toString());
      const body = Buffer.from(out.body, 'base64');
      return {
        getResponseCode: () => out.status,
        getContentText: () => body.toString('utf8'),
        getBlob: () => new Blob(body, out.headers['content-type'] || 'application/octet-stream'),
        getHeaders: () => out.headers,
      };
    },
  };

  const pad = (n) => String(n).padStart(2, '0');
  const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const Utilities = {
    formatDate(date, timeZone, format) {
      const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-US', { timeZone, year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', hourCycle: 'h23' })
          .formatToParts(date).map((p) => [p.type, p.value]),
      );
      return format.replace(/yyyy|MMM|MM|dd|d|HH|mm/g, (t) => ({
        yyyy: parts.year, MMM: MONTHS[parts.month - 1], MM: pad(parts.month), dd: pad(parts.day), d: String(Number(parts.day)), HH: pad(parts.hour), mm: pad(parts.minute),
      })[t]);
    },
  };

  const sandbox = {
    DriveApp,
    SpreadsheetApp,
    UrlFetchApp,
    Utilities,
    PropertiesService: {
      getScriptProperties: () => ({
        getProperty: (k) => (props.has(k) ? props.get(k) : null),
        setProperty: (k, v) => { props.set(k, String(v)); },
        deleteProperty: (k) => { props.delete(k); },
      }),
    },
    LockService: { getScriptLock: () => ({ tryLock: () => true, releaseLock: () => {} }) },
    ContentService: {
      MimeType: { JSON: 'application/json' },
      createTextOutput: (text) => {
        const out = { text, mime: 'text/plain', setMimeType: (m) => { out.mime = m; return out; }, getContent: () => text };
        return out;
      },
    },
    ScriptApp: {
      getService: () => ({ getUrl: () => service.url }),
      getProjectTriggers: () => [...triggers],
      deleteTrigger: (t) => triggers.splice(triggers.indexOf(t), 1),
      newTrigger: (fn) => {
        const t = { fn, minutes: null, getHandlerFunction: () => fn };
        const chain = { timeBased: () => chain, everyMinutes: (n) => { t.minutes = n; return chain; }, create: () => { triggers.push(t); return t; } };
        return chain;
      },
    },
    MailApp: { sendEmail: (to, subject, body) => mail.push({ to, subject, body }) },
    Session: { getEffectiveUser: () => ({ getEmail: () => userEmail }) },
    Logger: { log: (m) => logs.push(String(m)) },
  };

  const context = vm.createContext(sandbox);
  vm.runInContext(fs.readFileSync(path.join(__dirname, '..', '..', 'scripts', 'google-drive-backup.gs'), 'utf8'), context, { filename: 'google-drive-backup.gs' });

  return {
    script: context,
    props,
    triggers,
    mail,
    logs,
    fetches,
    service,
    // Test helpers for looking at "Drive".
    drive: {
      items,
      byName: (name) => [...items.values()].filter((i) => i.name === name && !i.trashed),
      childrenOf: (id, kind) => children(id, kind),
      spreadsheet: (id) => spreadsheetApi(get(id, 'file')),
    },
  };
}

module.exports = { createGoogle };
