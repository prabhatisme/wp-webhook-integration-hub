/**
 * Script properties: HUB_SIGNING_SECRET, HUB_SPREADSHEET_ID, HUB_SHEET_NAME.
 * Deploy as a web app that runs as the spreadsheet owner.
 */
function doPost(e) {
  const props = PropertiesService.getScriptProperties();
  const secret = props.getProperty('HUB_SIGNING_SECRET');
  const timestamp = e.parameter.ts || '';
  const signature = e.parameter.sig || '';
  const body = e.postData ? e.postData.contents : '';

  if (!secret || !/^[0-9]{1,12}$/.test(timestamp) || !/^sha256=[a-f0-9]{64}$/.test(signature) ||
      Math.abs(Math.floor(Date.now() / 1000) - Number(timestamp)) > 300 || body.length > 8192) {
    return acknowledgement(false);
  }

  const digest = Utilities.computeHmacSha256Signature(timestamp + '.' + body, secret, Utilities.Charset.UTF_8);
  const expected = 'sha256=' + digest.map(value => (value & 255).toString(16).padStart(2, '0')).join('');
  let difference = 0;
  for (let index = 0; index < expected.length; index++) {
    difference |= expected.charCodeAt(index) ^ signature.charCodeAt(index);
  }
  if (difference !== 0) {
    return acknowledgement(false);
  }

  const event = JSON.parse(body);
  if (!/^[0-9a-f-]{36}$/.test(event.id)) {
    return acknowledgement(false);
  }

  const lock = LockService.getScriptLock();
  lock.waitLock(5000);
  try {
    const sheet = SpreadsheetApp.openById(props.getProperty('HUB_SPREADSHEET_ID'))
      .getSheetByName(props.getProperty('HUB_SHEET_NAME'));
    const count = sheet.getLastRow();
    const exists = count > 0 && sheet.getRange(1, 1, count, 1)
      .createTextFinder(event.id).matchEntireCell(true).findNext();
    if (!exists) {
      sheet.appendRow([event.id, body]);
      SpreadsheetApp.flush();
    }
    return acknowledgement(true);
  } finally {
    lock.releaseLock();
  }
}

function acknowledgement(ok) {
  return ContentService.createTextOutput(JSON.stringify({ ok })).setMimeType(ContentService.MimeType.JSON);
}
