/**
 * KPIS Student Portal - backup to Google Drive.
 *
 * Runs on the Student Council's school Google account, every 15 minutes:
 *   1. If anything changed on the portal, saves a locked copy of the whole
 *      database to "Student Portal Backups / Database backups (encrypted)".
 *   2. Copies every uploaded photo and file (club logos, lunch menus, service
 *      hours evidence...) into "Student Portal Backups / Photos and files".
 *   3. Rewrites the "Service hours reports" Google Sheet: every report in
 *      full, and every student's totals. The sheet is a copy for reading;
 *      changes typed into it are overwritten and never reach the portal.
 *   4. Tells the portal how it went (Admin panel > Overview > Last backup),
 *      and emails this account if backups keep failing.
 *
 * Setup, step by step: docs/google-drive-backup.md in the portal's code.
 * In short: paste this file into a new Apps Script project, add the Script
 * properties PORTAL_URL and BACKUP_KEY, then run setup() once.
 *
 * Optional: publish it as a web app (Deploy > New deployment > Web app,
 * execute as me, access: Anyone) and the admin panel's "Back up to Drive now"
 * button can start a backup straight away. It only runs when the request
 * carries the same BACKUP_KEY.
 *
 * Nothing here can change the portal: the key only lets this script read
 * from it and report the result.
 */

var SETTINGS = {
  folderName: 'Student Portal Backups',
  databaseFolderName: 'Database backups (encrypted)',
  filesFolderName: 'Photos and files',
  sheetName: 'Service hours reports',
  indexFileName: 'backup-index.json',
  everyMinutes: 15,
  // Apps Script stops a run after 6 minutes; stop copying files before that
  // and carry on next time.
  timeBudgetMs: 4.5 * 60 * 1000,
  // Database copies: all from the last 7 days, then one a day for 90 days,
  // then one a month. The newest copy is never removed.
  keepAllDays: 7,
  keepDailyDays: 90,
  // A file removed from the portal stays here this long before it is binned.
  keepRemovedFilesDays: 30,
  // Email after this many failed runs in a row (45 minutes), then at most
  // every 6 hours while it is still failing.
  emailAfterFailures: 3,
  emailEveryHours: 6,
  timeZone: 'Asia/Bangkok',
};

var MIME_TYPES = {
  png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg', gif: 'image/gif', webp: 'image/webp',
  svg: 'image/svg+xml', pdf: 'application/pdf', heic: 'image/heic',
};

/** Run once by hand after adding the Script properties. */
function setup() {
  checkSettings_();
  var status = JSON.parse(call_('/api/backup/status').getContentText());
  if (!status.encryptionReady) throw new Error('The portal is missing BACKUP_ENCRYPTION_KEY. Set it on the server first.');
  folders_();
  spreadsheet_();
  ScriptApp.getProjectTriggers().forEach(function (trigger) {
    if (trigger.getHandlerFunction() === 'backup') ScriptApp.deleteTrigger(trigger);
  });
  ScriptApp.newTrigger('backup').timeBased().everyMinutes(SETTINGS.everyMinutes).create();
  Logger.log('Connected to the portal. Backups will run every ' + SETTINGS.everyMinutes + ' minutes. Running the first one now...');
  backup();
}

/** Stops the automatic backups (run setup() to start them again). */
function stopBackups() {
  ScriptApp.getProjectTriggers().forEach(function (trigger) {
    if (trigger.getHandlerFunction() === 'backup') ScriptApp.deleteTrigger(trigger);
  });
  Logger.log('Automatic backups stopped.');
}

/** What the trigger runs. Safe to run by hand at any time. */
function backup() {
  var result = runBackup_(false);
  if (result && !result.ok) throw new Error(result.message); // shows as Failed in Executions
}

/** The admin panel's "Back up to Drive now" button (when published as a web app). */
function doPost(e) {
  var sent = {};
  try {
    sent = JSON.parse(e && e.postData ? e.postData.contents : '{}');
  } catch (err) {}
  var key = PropertiesService.getScriptProperties().getProperty('BACKUP_KEY');
  var result = !key || sent.key !== key
    ? { ok: false, message: 'Wrong key.' }
    : runBackup_(true) || { ok: false, message: 'Another backup is running. Try again in a minute.' };
  return ContentService.createTextOutput(JSON.stringify({ ok: result.ok, message: result.message || '', savedFile: result.savedFile || '' }))
    .setMimeType(ContentService.MimeType.JSON);
}

function doGet() {
  return ContentService.createTextOutput('KPIS Student Portal backup.');
}

// One backup run. `force` saves a database copy even if nothing changed.
// Returns the result, or null when another run is still going.
function runBackup_(force) {
  var lock = LockService.getScriptLock();
  if (!lock.tryLock(force ? 30000 : 1000)) return null; // the last run is still going
  var started = Date.now();
  var props = PropertiesService.getScriptProperties();
  var result = { ok: true };
  try {
    checkSettings_();
    var status = JSON.parse(call_('/api/backup/status').getContentText());
    var f = folders_();
    var changed = false;

    if (force || status.database !== props.getProperty('LAST_DATABASE')) {
      result.savedFile = saveDatabase_(f.database, props);
      pruneDatabaseCopies_(f.database);
      changed = true;
    }

    var index = readIndex_(f.root);
    // Once a day, also check that every copied file is still in Drive (in
    // case someone deleted one there), and copy it again if not.
    var fullCheck = Date.now() - Number(index.checkedAt || 0) > 24 * 60 * 60 * 1000;
    if (status.files !== index.fingerprint || fullCheck) {
      var sync = syncFiles_(f.files, index, started, fullCheck);
      result.filesLeft = sync.left;
      changed = changed || sync.copied > 0 || sync.binned > 0;
      if (sync.left === 0) {
        index.fingerprint = status.files;
        if (fullCheck) index.checkedAt = Date.now();
      }
      writeIndex_(f.root, index);
    }

    var sheet = spreadsheet_();
    var sheetState = SHEET_LAYOUT + ':' + status.database + status.files;
    if (changed || props.getProperty('LAST_SHEET') !== sheetState) {
      writeSheet_(sheet, JSON.parse(call_('/api/backup/reports').getContentText()), index);
      if (!result.filesLeft) props.setProperty('LAST_SHEET', sheetState);
    }
    result.folderUrl = f.root.getUrl();
    result.sheetUrl = sheet.getUrl();
    result.webAppUrl = webAppUrl_();
    succeeded_(props);
  } catch (err) {
    result = { ok: false, message: String(err && err.message ? err.message : err) };
    failed_(props, result.message);
  } finally {
    try {
      call_('/api/backup/result', { method: 'post', contentType: 'application/json', payload: JSON.stringify(result) });
    } catch (e) {
      // The portal could not be reached; failed_() has already counted it.
    }
    lock.releaseLock();
  }
  return result;
}

// This script's web app address, if it has been published as one.
function webAppUrl_() {
  try {
    var url = ScriptApp.getService().getUrl();
    return url && /\/exec$/.test(url) ? url : '';
  } catch (e) {
    return '';
  }
}

// --- Talking to the portal -------------------------------------------------

function checkSettings_() {
  var props = PropertiesService.getScriptProperties();
  var url = props.getProperty('PORTAL_URL');
  if (!url || !props.getProperty('BACKUP_KEY')) {
    throw new Error('Add PORTAL_URL and BACKUP_KEY under Project Settings > Script properties, then run setup again.');
  }
  if (!/^https:\/\//.test(url) && !/^http:\/\/localhost[:/]/.test(url)) throw new Error('PORTAL_URL must start with https://');
}

function call_(path, options) {
  var props = PropertiesService.getScriptProperties();
  var base = props.getProperty('PORTAL_URL').replace(/\/+$/, '');
  var request = {
    headers: { Authorization: 'Bearer ' + props.getProperty('BACKUP_KEY') },
    muteHttpExceptions: true,
    followRedirects: false,
  };
  if (options) for (var k in options) request[k] = options[k];
  var res = UrlFetchApp.fetch(base + path, request);
  var code = res.getResponseCode();
  if (code === 200) return res;
  if (code >= 300 && code < 400) {
    var to = res.getHeaders().Location || res.getHeaders().location || '';
    throw new Error('PORTAL_URL is being redirected' + (to ? ' to ' + to : '') + '. Use the exact address the site opens at.');
  }
  var message = '';
  try {
    message = JSON.parse(res.getContentText()).error || '';
  } catch (e) {}
  if (code === 401) message = 'the backup key is wrong. Check BACKUP_KEY in Script properties';
  throw new Error('The portal answered ' + code + (message ? ': ' + message : '') + ' (' + path.split('?')[0] + ')');
}

// --- Folders ----------------------------------------------------------------

function folders_() {
  var root = keptFolder_('ROOT_FOLDER_ID', function () {
    return DriveApp.createFolder(SETTINGS.folderName);
  });
  return {
    root: root,
    database: keptFolder_('DATABASE_FOLDER_ID', function () {
      return root.createFolder(SETTINGS.databaseFolderName);
    }),
    files: keptFolder_('FILES_FOLDER_ID', function () {
      return root.createFolder(SETTINGS.filesFolderName);
    }),
  };
}

// A folder made once and remembered by its ID, so renaming or moving it in
// Drive is fine. Made again if it was deleted.
function keptFolder_(property, make) {
  var props = PropertiesService.getScriptProperties();
  var id = props.getProperty(property);
  if (id) {
    try {
      var folder = DriveApp.getFolderById(id);
      if (!folder.isTrashed()) return folder;
    } catch (e) {}
  }
  var made = make();
  props.setProperty(property, made.getId());
  // A new files folder starts empty, so everything is copied again.
  if (property === 'FILES_FOLDER_ID') props.deleteProperty('LAST_SHEET');
  return made;
}

// --- Database copies --------------------------------------------------------

function saveDatabase_(folder, props) {
  var res = call_('/api/backup/database');
  var name = 'portal-' + Utilities.formatDate(new Date(), SETTINGS.timeZone, 'yyyy-MM-dd-HHmm') + '.kpisbak';
  folder.createFile(res.getBlob().setName(name).setContentType('application/octet-stream'));
  var headers = res.getHeaders();
  var fingerprint = headers['X-Backup-Fingerprint'] || headers['x-backup-fingerprint'];
  if (fingerprint) props.setProperty('LAST_DATABASE', fingerprint);
  return name;
}

function pruneDatabaseCopies_(folder) {
  var copies = [];
  var it = folder.getFiles();
  while (it.hasNext()) {
    var file = it.next();
    if (/\.kpisbak$/.test(file.getName())) copies.push(file);
  }
  copies.sort(function (a, b) {
    return b.getDateCreated() - a.getDateCreated();
  });
  var day = 24 * 60 * 60 * 1000;
  var now = Date.now();
  var seen = {};
  copies.forEach(function (file, i) {
    if (i === 0) return; // never the newest
    var created = file.getDateCreated();
    var age = now - created.getTime();
    if (age < SETTINGS.keepAllDays * day) return;
    var bucket = age < SETTINGS.keepDailyDays * day
      ? Utilities.formatDate(created, SETTINGS.timeZone, 'yyyy-MM-dd')
      : Utilities.formatDate(created, SETTINGS.timeZone, 'yyyy-MM');
    if (seen[bucket]) file.setTrashed(true); // in Drive's bin for 30 days
    else seen[bucket] = true;
  });
}

// --- Photos and files -------------------------------------------------------

// backup-index.json in the backup folder remembers what has been copied:
// { fingerprint, checkedAt, files: { path: { size, modified, id, goneSince } }, folders: { path: id } }
function readIndex_(root) {
  var found = root.getFilesByName(SETTINGS.indexFileName);
  if (found.hasNext()) {
    try {
      var index = JSON.parse(found.next().getBlob().getDataAsString());
      index.files = index.files || {};
      index.folders = index.folders || {};
      return index;
    } catch (e) {}
  }
  return { fingerprint: '', files: {}, folders: {} };
}

function writeIndex_(root, index) {
  var text = JSON.stringify(index);
  var found = root.getFilesByName(SETTINGS.indexFileName);
  if (found.hasNext()) found.next().setContent(text);
  else root.createFile(SETTINGS.indexFileName, text, 'application/json');
}

function syncFiles_(filesFolder, index, started, fullCheck) {
  var list = JSON.parse(call_('/api/backup/files').getContentText()).files;
  var onPortal = {};
  var todo = [];
  list.forEach(function (file) {
    onPortal[file.path] = true;
    var had = index.files[file.path];
    if (had && had.goneSince) delete had.goneSince;
    if (!had || had.size !== file.size || had.modified !== file.modified || (fullCheck && !driveFileExists_(had.id))) todo.push(file);
  });

  var copied = 0;
  for (var i = 0; i < todo.length; i++) {
    if (Date.now() - started > SETTINGS.timeBudgetMs) break;
    var file = todo[i];
    var parts = file.path.split('/');
    var name = parts.pop();
    var folder = subfolder_(filesFolder, index, parts);
    var blob = call_('/api/backup/file?path=' + encodeURIComponent(file.path)).getBlob().setName(name);
    var ext = (name.split('.').pop() || '').toLowerCase();
    if (MIME_TYPES[ext]) blob.setContentType(MIME_TYPES[ext]);
    var old = index.files[file.path];
    var made = folder.createFile(blob);
    if (old && old.id) binDriveFile_(old.id);
    index.files[file.path] = { size: file.size, modified: file.modified, id: made.getId() };
    copied++;
  }

  // Files deleted on the portal are kept for a while, then binned.
  var binned = 0;
  var now = Date.now();
  Object.keys(index.files).forEach(function (path) {
    if (onPortal[path]) return;
    var entry = index.files[path];
    if (!entry.goneSince) entry.goneSince = now;
    else if (now - entry.goneSince > SETTINGS.keepRemovedFilesDays * 24 * 60 * 60 * 1000) {
      binDriveFile_(entry.id);
      delete index.files[path];
      binned++;
    }
  });
  return { copied: copied, left: todo.length - copied, binned: binned };
}

function subfolder_(filesFolder, index, parts) {
  var folder = filesFolder;
  var path = '';
  parts.forEach(function (part) {
    path = path ? path + '/' + part : part;
    var id = index.folders[path];
    var found = null;
    if (id) {
      try {
        found = DriveApp.getFolderById(id);
        if (found.isTrashed()) found = null;
      } catch (e) {
        found = null;
      }
    }
    if (!found) {
      found = folder.createFolder(part);
      index.folders[path] = found.getId();
    }
    folder = found;
  });
  return folder;
}

function driveFileExists_(id) {
  if (!id) return false;
  try {
    return !DriveApp.getFileById(id).isTrashed();
  } catch (e) {
    return false;
  }
}

function binDriveFile_(id) {
  try {
    DriveApp.getFileById(id).setTrashed(true);
  } catch (e) {}
}

// --- The "Service hours reports" sheet --------------------------------------

function spreadsheet_() {
  var props = PropertiesService.getScriptProperties();
  var id = props.getProperty('SHEET_ID');
  if (id) {
    try {
      if (!DriveApp.getFileById(id).isTrashed()) return SpreadsheetApp.openById(id);
    } catch (e) {}
  }
  var made = SpreadsheetApp.create(SETTINGS.sheetName);
  DriveApp.getFileById(made.getId()).moveTo(folders_().root);
  props.setProperty('SHEET_ID', made.getId());
  props.deleteProperty('LAST_SHEET');
  return made;
}

// Raise this when the sheet's layout changes, so that pasting in the new
// script rewrites the sheet straight away.
var SHEET_LAYOUT = 2;

var REPORT_COLUMNS = [
  ['Student', 'student', 160], ['Email', 'email', 200], ['Grade now', 'gradeNow', 80], ['Grade when done', 'gradeWhenDone', 80],
  ['Project title', 'title', 220], ['Club or organization', 'with', 160], ['Start date', 'startDate', 90], ['End date', 'endDate', 90],
  ['Hours', 'hours', 60], ['Status', 'status', 130], ['UN goals', 'unGoals', 180], ['Need in the community', 'need', 260],
  ['Investigation', 'investigation', 260], ['Planning', 'planning', 260], ['What they did', 'action', 260], ['Reflection', 'reflection', 260],
  ['Hours by task', 'tasks', 220], ['Advisor', 'advisor', 140], ['Advisor contact', 'advisorContact', 160], ['Links', 'links', 200],
  ['Photos and files', 'evidence', 200], ['Coordinator note', 'note', 220], ['Reviewed by', 'reviewedBy', 160], ['Admin initials', 'approvedBy', 80],
  ['Reviewed at', 'reviewedOn', 120], ['Sent in at', 'submittedOn', 120], ['Where it came from', 'source', 160],
];

var STUDENT_COLUMNS = [
  ['Student', 'student', 180], ['Email', 'email', 220], ['Grade', 'grade', 90], ['Approved hours (all years)', 'approved', 120],
  ['Approved this school year', 'approvedThisYear', 120], ['Waiting for approval', 'waiting', 120], ['Hours to graduate', 'target', 110], ['Still needed', 'stillNeeded', 100],
];

function writeSheet_(spreadsheet, data, index) {
  var updated = Utilities.formatDate(new Date(), SETTINGS.timeZone, 'd MMM yyyy, HH:mm');

  var reports = tab_(spreadsheet, 'Reports', 0);
  var rows = data.reports.map(function (r) {
    return REPORT_COLUMNS.map(function (c) {
      return c[1] === 'links' || c[1] === 'evidence' ? '' : cell_(r[c[1]]);
    });
  });
  fill_(reports, REPORT_COLUMNS, rows);
  if (rows.length) {
    var linkCol = column_(REPORT_COLUMNS, 'links');
    var fileCol = column_(REPORT_COLUMNS, 'evidence');
    reports.getRange(2, linkCol, rows.length, 1).setRichTextValues(data.reports.map(function (r) {
      return [linked_(r.links.map(function (url) {
        return { text: url, url: url };
      }))];
    }));
    reports.getRange(2, fileCol, rows.length, 1).setRichTextValues(data.reports.map(function (r) {
      return [linked_(r.evidence.map(function (e) {
        var copy = index.files[e.path];
        return { text: e.name, url: copy && copy.id ? 'https://drive.google.com/file/d/' + copy.id + '/view' : '' };
      }))];
    }));
  }

  var students = tab_(spreadsheet, 'Students', 1);
  fill_(students, STUDENT_COLUMNS, data.students.map(function (s) {
    s.stillNeeded = Math.max(0, Math.round((s.target - s.approved) * 100) / 100);
    return STUDENT_COLUMNS.map(function (c) {
      return cell_(s[c[1]]);
    });
  }));

  var about = tab_(spreadsheet, 'About', 2);
  about.clear();
  about.getRange(1, 1, 6, 1).setValues([
    ['Service hours reports: a copy from the KPIS Student Portal'],
    ['Last updated: ' + updated + ' (Bangkok time). School year from ' + data.yearStart + '.'],
    ['This sheet is rewritten automatically whenever something changes on the portal. Anything typed here will be overwritten.'],
    ['To change hours or reports, use the portal. Photos and files are in the "' + SETTINGS.filesFolderName + '" folder next to this sheet.'],
    ['Reports: ' + data.reports.length + ', newest first (the last one sent in, approved or declined is at the top). Times are Bangkok time. Students: ' + data.students.length + '.'],
    ['Set up by the Student Council. See docs/google-drive-backup.md in the portal code.'],
  ]);
  about.getRange(1, 1).setFontWeight('bold');
  about.setColumnWidth(1, 700);
}

// Text that starts like a formula is kept as text, so a report title such as
// "=IMPORTXML(...)" never runs in the sheet.
function cell_(value) {
  if (value === null || value === undefined) return '';
  if (typeof value === 'string' && /^[=+\-@]/.test(value)) return "'" + value;
  return value;
}

function column_(columns, key) {
  for (var i = 0; i < columns.length; i++) if (columns[i][1] === key) return i + 1;
  throw new Error('No column ' + key);
}

function tab_(spreadsheet, name, position) {
  var sheet = spreadsheet.getSheetByName(name);
  if (sheet) return sheet;
  // A new spreadsheet starts with one empty "Sheet1": use it for the first tab.
  var first = spreadsheet.getSheets()[0];
  if (position === 0 && first && first.getName() === 'Sheet1') return first.setName(name);
  return spreadsheet.insertSheet(name, position);
}

function fill_(sheet, columns, rows) {
  sheet.clear();
  var protections = sheet.getProtections(SpreadsheetApp.ProtectionType.SHEET);
  if (!protections.length) sheet.protect().setWarningOnly(true);
  sheet.getRange(1, 1, 1, columns.length).setValues([columns.map(function (c) {
    return c[0];
  })]).setFontWeight('bold');
  sheet.setFrozenRows(1);
  columns.forEach(function (c, i) {
    sheet.setColumnWidth(i + 1, c[2]);
  });
  if (rows.length) sheet.getRange(2, 1, rows.length, columns.length).setValues(rows).setWrapStrategy(SpreadsheetApp.WrapStrategy.CLIP);
}

// "a, b, c" with each part linked where there is a link.
function linked_(items) {
  var text = items.map(function (i) {
    return i.text;
  }).join(', ');
  var builder = SpreadsheetApp.newRichTextValue().setText(text);
  var at = 0;
  items.forEach(function (i) {
    if (i.url && i.text) builder.setLinkUrl(at, at + i.text.length, i.url);
    at += i.text.length + 2;
  });
  return builder.build();
}

// --- When it goes wrong -----------------------------------------------------

function succeeded_(props) {
  var failures = Number(props.getProperty('FAILURES') || 0);
  props.setProperty('FAILURES', '0');
  if (failures >= SETTINGS.emailAfterFailures) {
    email_('Student portal backups are working again', 'The backup to Google Drive is working again after ' + failures + ' failed runs.');
    props.deleteProperty('LAST_EMAIL');
  }
}

function failed_(props, message) {
  var failures = Number(props.getProperty('FAILURES') || 0) + 1;
  props.setProperty('FAILURES', String(failures));
  if (failures < SETTINGS.emailAfterFailures) return;
  var last = Number(props.getProperty('LAST_EMAIL') || 0);
  if (Date.now() - last < SETTINGS.emailEveryHours * 60 * 60 * 1000) return;
  props.setProperty('LAST_EMAIL', String(Date.now()));
  email_(
    'Student portal backup is failing',
    'The backup of the KPIS Student Portal to Google Drive has failed ' + failures + ' times in a row.\n\n' +
      'Last error: ' + message + '\n\n' +
      'What to check: is the site up? Did anyone change BACKUP_API_KEY on the server or BACKUP_KEY in this script? ' +
      'See docs/google-drive-backup.md, "When something goes wrong".',
  );
}

function email_(subject, body) {
  try {
    MailApp.sendEmail(Session.getEffectiveUser().getEmail(), subject, body);
  } catch (e) {
    Logger.log('Could not send the email: ' + e);
  }
}
