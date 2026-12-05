<?php
// Loads the school's community service running record (one tab per student)
// into the portal as approved activities with no project report.
//
//   php scripts/php/import-cs-hours.php "path/to/workbook.xlsx"           (dry run: changes nothing)
//   php scripts/php/import-cs-hours.php "path/to/workbook.xlsx" --apply   (writes to the database)
//   --date-fix "8-Aug-0205=2025-08-08"                                    (repeatable: a date typed wrongly in the sheet)
//   --id-fix 241920=20241920                                              (repeatable: an ID typed wrongly on a tab)
//
// A tab belongs to the account <ID number>@kpis.ac.th (the ID is on the tab).
// Tabs with no matching account are listed and skipped. Running it again is
// safe: a row that was already imported is not added twice.

require dirname(__DIR__, 2) . '/app/bootstrap.php';

// ---- Reading an .xlsx (a zip of XML files) ----

function xml_decode(string $text): string
{
    $text = str_replace(['&lt;', '&gt;', '&quot;', '&apos;'], ['<', '>', '"', "'"], $text);
    $text = preg_replace_callback('/&#(\d+);/', fn($m) => mb_chr((int) $m[1]), $text);
    return str_replace('&amp;', '&', $text);
}

function read_workbook(string $file): array
{
    $zip = new ZipArchive();
    if ($zip->open($file, ZipArchive::RDONLY) !== true) throw new RuntimeException('This is not an .xlsx file.');
    $read = fn(string $name) => $zip->getFromName($name) ?: '';

    preg_match_all('/<si>([\s\S]*?)<\/si>/', $read('xl/sharedStrings.xml'), $si);
    $strings = array_map(function ($inner) {
        preg_match_all('/<t[^>]*>([\s\S]*?)<\/t>/', $inner, $t);
        return xml_decode(implode('', $t[1]));
    }, $si[1]);

    $rels = [];
    preg_match_all('/<Relationship\b[^>]*>/', $read('xl/_rels/workbook.xml.rels'), $tags);
    foreach ($tags[0] as $tag) {
        preg_match('/Id="([^"]*)"/', $tag, $id);
        preg_match('/Target="([^"]*)"/', $tag, $target);
        $rels[$id[1]] = $target[1];
    }

    $sheets = [];
    preg_match_all('/<sheet\b[^>]*>/', $read('xl/workbook.xml'), $tags);
    foreach ($tags[0] as $tag) {
        preg_match('/r:id="([^"]*)"/', $tag, $rid);
        preg_match('/name="([^"]*)"/', $tag, $name);
        $xml = $read('xl/' . preg_replace('#^/?(xl/)?#', '', $rels[$rid[1]]));
        preg_match_all('/<row\b[^>]*\br="(\d+)"[^>]*>([\s\S]*?)<\/row>/', $xml, $rowMatches, PREG_SET_ORDER);
        $rows = [];
        foreach ($rowMatches as [, $rowNumber, $body]) {
            $cells = [];
            preg_match_all('/<c\b([^>]*?)(?:\/>|>([\s\S]*?)<\/c>)/', $body, $cellMatches, PREG_SET_ORDER);
            foreach ($cellMatches as $c) {
                if (!preg_match('/<v>([\s\S]*?)<\/v>/', $c[2] ?? '', $value)) continue;
                preg_match('/r="([A-Z]+)\d+"/', $c[1], $column);
                $cells[$column[1]] = preg_match('/ t="s"/', $c[1]) ? $strings[(int) $value[1]] : xml_decode($value[1]);
            }
            if ($cells) $rows[] = ['number' => (int) $rowNumber, 'cells' => $cells];
        }
        $sheets[] = ['name' => xml_decode($name[1]), 'rows' => $rows];
    }
    return $sheets;
}

// ---- Turning a tab into activities ----

function iso_date(string $cell, array $fixes): string
{
    if ($cell === '') return '';
    if (isset($fixes[$cell])) return $fixes[$cell];
    // A spreadsheet date: days since 30 December 1899.
    if (preg_match('/^\d+(\.\d+)?$/', $cell)) return gmdate('Y-m-d', (int) floor((float) $cell) * 86400 - 2209161600);
    $months = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];
    if (!preg_match('/^(\d{1,2})-([A-Za-z]{3})[a-z]*-(\d{4})$/', $cell, $m)) return '';
    $month = array_search(strtolower($m[2]), $months, true);
    return $month === false ? '' : sprintf('%s-%02d-%02d', $m[3], $month + 1, $m[1]);
}

function read_tab(array $sheet, array $fixes): array
{
    $name = '';
    $id = '';
    $activities = [];
    foreach ($sheet['rows'] as ['number' => $number, 'cells' => $cells]) {
        if (($cells['H'] ?? '') === 'Student name:') $name = $cells['I'] ?? '';
        if (($cells['H'] ?? '') === 'ID Number:') $id = isset($cells['I']) ? (string) round((float) $cells['I']) : '';
        if ($number === 1 || empty($cells['C']) || !((float) ($cells['D'] ?? 0) > 0)) continue;
        $activities[] = [
            'row' => $number,
            'date' => iso_date($cells['A'] ?? '', $fixes),
            'grade' => (int) ($cells['B'] ?? 0) ?: null,
            'title' => trim($cells['C']),
            'hours' => CsHours::round2((float) $cells['D']),
            'staff' => trim($cells['E'] ?? ''),
            'initials' => strtoupper(trim($cells['F'] ?? '')),
        ];
    }
    return ['sheet' => $sheet['name'], 'name' => $name, 'id' => $id, 'activities' => $activities];
}

// ---- Main ----

$args = array_slice($argv, 1);
$file = null;
$apply = false;
$fixes = [];
$idFixes = [];
for ($i = 0; $i < count($args); $i++) {
    if ($args[$i] === '--apply') $apply = true;
    elseif ($args[$i] === '--date-fix' || $args[$i] === '--id-fix') {
        [$from, $to] = array_pad(explode('=', $args[++$i] ?? '', 2), 2, '');
        if ($args[$i - 1] === '--date-fix') $fixes[$from] = $to;
        else $idFixes[$from] = $to;
    } elseif (!str_starts_with($args[$i], '--')) $file = $args[$i];
}
if (!$file) {
    fwrite(STDERR, "Usage: php scripts/php/import-cs-hours.php <workbook.xlsx> [--apply] [--date-fix \"8-Aug-0205=2025-08-08\"]\n");
    exit(1);
}

$tabs = [];
foreach (read_workbook($file) as $sheet) {
    if (in_array($sheet['name'], ['Instructions', 'Sample'], true)) continue;
    $tab = read_tab($sheet, $fixes);
    if ($tab['activities']) $tabs[] = $tab;
}

$all = Db::read('csHours');
$already = array_flip(array_filter(array_column($all, 'importKey')));
$added = [];
$skippedTabs = 0;
foreach ($tabs as $tab) {
    $accountId = $idFixes[$tab['id']] ?? $tab['id'];
    $student = Db::findByEmail($accountId . Config::SCHOOL_DOMAIN);
    if (!$student) {
        $skippedTabs++;
        echo "- {$tab['sheet']}: no account for $accountId" . Config::SCHOOL_DOMAIN . ', skipped (' . count($tab['activities']) . " activities)\n";
        continue;
    }
    $fresh = array_values(array_filter($tab['activities'], fn($a) => !isset($already["{$tab['id']}:{$a['row']}"])));
    foreach ($fresh as $a) {
        $added[] = [
            'id' => Util::uuid(), 'importKey' => "{$tab['id']}:{$a['row']}", 'studentId' => $student['id'], 'title' => $a['title'],
            'clubId' => '', 'clubName' => '', 'organization' => '', 'date' => $a['date'], 'endDate' => '', 'grade' => $a['grade'],
            'sdgs' => [], 'links' => [], 'evidence' => [], 'tasks' => [], 'hours' => $a['hours'], 'advisorName' => $a['staff'],
            'advisorContact' => '', 'status' => 'approved', 'approvedBy' => $a['initials'], 'note' => '', 'studentSeen' => true,
            'createdAt' => Util::nowIso(),
        ];
    }
    $undated = count(array_filter($fresh, fn($a) => $a['date'] === ''));
    echo "+ {$tab['sheet']}: " . count($fresh) . ' new of ' . count($tab['activities']) . ' activities, '
        . CsHours::round2(array_sum(array_column($fresh, 'hours'))) . ' hours' . ($undated ? ", $undated with no date" : '') . "\n";
}

echo "\n" . count($added) . ' activities (' . CsHours::round2(array_sum(array_column($added, 'hours'))) . ' hours) for '
    . (count($tabs) - $skippedTabs) . " students; $skippedTabs tabs skipped.\n";
$large = array_filter($added, fn($e) => $e['hours'] > 60);
if ($large) echo 'Check these in the sheet (over 60 hours): ' . implode('; ', array_map(fn($e) => "{$e['title']} ({$e['hours']})", $large)) . "\n";

if (!$apply) echo "Dry run: nothing was changed. Add --apply to write these.\n";
elseif ($added) {
    Db::write('csHours', [...$all, ...$added]);
    echo "Written.\n";
}
