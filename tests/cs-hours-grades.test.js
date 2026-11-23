const test = require('node:test');
const assert = require('node:assert/strict');

const { gradeAtDate, entryGrade, gradeTotals, initialsOf } = require('../server/utils/csHours');

const TODAY = '2026-11-23';

test('the grade a project was done in is worked out from the date and the current grade', () => {
  assert.equal(gradeAtDate('Grade 12', '2026-10-18', TODAY), 12);
  assert.equal(gradeAtDate('Grade 12', '2026-08-08', TODAY), 12);
  assert.equal(gradeAtDate('Grade 12', '2026-07-01', TODAY), 11);
  assert.equal(gradeAtDate('Grade 12', '2025-06-25', TODAY), 10);
  assert.equal(gradeAtDate('Grade 12', '2020-01-01', TODAY), 9);
  assert.equal(gradeAtDate('Teacher', '2026-10-18', TODAY), null);
});

test('an imported activity keeps the grade written in the sheet, and one with no date still counts', () => {
  const imported = { status: 'approved', grade: 9, date: '', hours: 4 };
  assert.equal(entryGrade(imported, 'Grade 12', TODAY), 9);
  assert.equal(entryGrade({ date: '', hours: 1 }, 'Grade 12', TODAY), null);
  const totals = gradeTotals([imported, { status: 'approved', date: '2026-10-18', hours: 8 }, { status: 'pending', date: '2026-10-19', hours: 5 }], 'Grade 12', TODAY);
  assert.deepEqual(totals, { 9: 4, 10: 0, 11: 0, 12: 8 });
});

test('admin initials come from the reviewer name', () => {
  assert.equal(initialsOf('Gia M Mee'), 'GMM');
  assert.equal(initialsOf(''), '');
});
