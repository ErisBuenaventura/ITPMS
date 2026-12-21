<?php
// export_pptx.php — fills assets/templates/report_template.pptx with project data.
// Optional: ?from=2026-10-01&to=2026-12-31 (default: current quarter)
ob_start(); // holds stray warnings so they can't corrupt the file
ini_set('display_errors', '0');
require_once __DIR__ . '/auth.php';
require_login();
date_default_timezone_set('Asia/Manila');

const ROWS_PER_SLIDE = 7;
const A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

try {
    if (!class_exists('ZipArchive')) throw new Exception('PHP zip extension is off. Enable extension=zip in php.ini and restart Apache.');
    // key => [heading, relative width, left aligned]
    $COLS = ['no'=>['No.',0.7,0], 'name'=>['Project',2.8,1], 'status'=>['Status',1.5,0], 'progress'=>['Progress',1.3,0],
        'priority'=>['Priority',1.3,0], 'start'=>['Start Date',1.5,0], 'end'=>['Target End',1.5,0], 'budget'=>['Budget',1.5,0],
        'desc'=>['Description',2.8,1], 'prev'=>['Previous Update',2.6,0], 'cur'=>['Current Update',2.6,0]];
    $order = "ORDER BY FIELD(status,'Not Started','Onhold','Ongoing','Completed','Cancelled'), start_date, id";

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        show_filter_page($pdo->query("SELECT * FROM projects $order")->fetchAll(PDO::FETCH_ASSOC), $COLS);
        exit;
    }

    $ids  = array_values(array_filter((array)($_POST['ids'] ?? []), 'is_string'));
    $show = array_values(array_intersect(array_keys($COLS), (array)($_POST['cols'] ?? [])));
    if (!$ids || !$show) exit('Select at least one project and one column. Press Back and try again.');
    $st = $pdo->prepare("SELECT * FROM projects WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ") $order");
    $st->execute($ids);
    $projects = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$projects) exit('No matching projects found.');

    // Covered period: the dates you filtered by, otherwise the selected projects' start dates
    $dates = array_filter(array_column($projects, 'start_date'));
    $from = ($_POST['from'] ?? '') ?: ($dates ? min($dates) : date('Y-m-d'));
    $to   = ($_POST['to'] ?? '')   ?: ($dates ? max($dates) : date('Y-m-d'));

    $h = $pdo->prepare("SELECT notes FROM progress_history WHERE project_id = ? AND TRIM(COALESCE(notes,'')) <> '' ORDER BY entry_date");
    $rows = [];
    foreach ($projects as $i => $p) {
        $h->execute([$p['id']]);
        $notes = $h->fetchAll(PDO::FETCH_COLUMN);
        $n = count($notes);
        $prev = trim((string)($p['notes'] ?? ''));
        $cur = '';
        if ($n >= 2) { $prev = $notes[$n - 2]; $cur = $notes[$n - 1]; }
        elseif ($n === 1 && trim($notes[0]) !== $prev) { $cur = $notes[0]; }
        if ($cur === '' && $p['status'] === 'Completed') $cur = 'Done';
        $rows[] = ['no'=>$i + 1, 'name'=>$p['name'], 'status'=>$p['status'] === 'Onhold' ? 'On Hold' : $p['status'],
            'progress'=>(int)$p['progress'] . '%', 'priority'=>$p['priority'], 'start'=>$p['start_date'] ?: '—',
            'end'=>$p['end_date'] ?: '—', 'budget'=>'₱' . number_format((float)$p['budget'], 2),
            'desc'=>$p['description'] ?: '—', 'prev'=>$prev ?: '—', 'cur'=>$cur ?: '—'];
    }

    $tmp = tempnam(sys_get_temp_dir(), 'ppt');
    if (!copy(__DIR__ . '/assets/templates/report_template.pptx', $tmp)) throw new Exception('Template not found.');
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) throw new Exception('Cannot open template.');

    // Cover slide: date and covered period
    $s1 = $zip->getFromName('ppt/slides/slide1.xml');
    $s1 = preg_replace('/>(JANUARY|FEBRUARY|MARCH|APRIL|MAY|JUNE|JULY|AUGUST|SEPTEMBER|OCTOBER|NOVEMBER|DECEMBER) \d{1,2}, \d{4}</', '>' . strtoupper(date('F j, Y')) . '<', $s1);
    $period = strtoupper(date('F', strtotime($from)) . ' - ' . date('F', strtotime($to)));
    $s1 = preg_replace('/COVERED PERIOD: [^<]*/', 'COVERED PERIOD: ' . $period, $s1);
    $zip->addFromString('ppt/slides/slide1.xml', $s1);

    $slide = $zip->getFromName('ppt/slides/slide3.xml');
    $rels  = $zip->getFromName('ppt/slides/_rels/slide3.xml.rels');
    $pages = array_chunk($rows, ROWS_PER_SLIDE);

    $types = $zip->getFromName('[Content_Types].xml');
    $pr    = $zip->getFromName('ppt/_rels/presentation.xml.rels');
    $main  = $zip->getFromName('ppt/presentation.xml');

    foreach ($pages as $pi => $page) {
        $doc = new DOMDocument();
        $doc->loadXML($slide);
        $tbl = $doc->getElementsByTagNameNS(A, 'tbl')->item(0);

        $trs = iterator_to_array($tbl->getElementsByTagNameNS(A, 'tr'));
        if (count($trs) < 2) throw new Exception('The template table needs a header row and a data row.');
        $head = $trs[0]; $base = $trs[1];
        // Keep one cell of each style to copy: header, centered body, left-aligned body
        $hc = $head->getElementsByTagNameNS(A, 'tc')->item(1)->cloneNode(true);
        $left = $base->getElementsByTagNameNS(A, 'tc')->item(1)->cloneNode(true);
        $mid = $base->getElementsByTagNameNS(A, 'tc')->item(3)->cloneNode(true);
        foreach ($trs as $tr) $tbl->removeChild($tr);

        $grid = $tbl->getElementsByTagNameNS(A, 'tblGrid')->item(0);
        $total = 0;
        foreach (iterator_to_array($grid->getElementsByTagNameNS(A, 'gridCol')) as $g) {
            $total += (int)$g->getAttribute('w'); $grid->removeChild($g);
        }
        $weight = array_sum(array_map(fn($k) => $COLS[$k][1], $show));
        foreach ($show as $k) {
            $g = $doc->createElementNS(A, 'a:gridCol');
            $g->setAttribute('w', (string)(int)($total * $COLS[$k][1] / $weight));
            $grid->appendChild($g);
        }

        foreach (array_merge([null], $page) as $values) {
            $tr = $doc->createElementNS(A, 'a:tr');
            $tr->setAttribute('h', '600000');
            foreach ($show as $k) {
                $tc = ($values === null ? $hc : ($COLS[$k][2] ? $left : $mid))->cloneNode(true);
                foreach (iterator_to_array($tc->getElementsByTagNameNS(A, 'hlinkClick')) as $x) $x->parentNode->removeChild($x);
                $text = $values === null ? $COLS[$k][0] : mb_strimwidth(trim(preg_replace('/\s+/', ' ', (string)$values[$k])), 0, 70, '…', 'UTF-8');
                foreach ($tc->getElementsByTagNameNS(A, 't') as $n => $t) $t->textContent = $n ? '' : $text;
                if (count($show) > 7) foreach (['r', 'rPr', 'endParaRPr'] as $tag) {
                    if ($tag !== 'r') foreach ($tc->getElementsByTagNameNS(A, $tag) as $f) $f->setAttribute('sz', '1200');
                }
                $tr->appendChild($tc);
            }
            $tbl->appendChild($tr);
        }

        if ($pi === 0) { $zip->addFromString('ppt/slides/slide3.xml', $doc->saveXML()); continue; }

        // Extra table slides
        $num = 100 + $pi;
        $zip->addFromString("ppt/slides/slide$num.xml", $doc->saveXML());
        $zip->addFromString("ppt/slides/_rels/slide$num.xml.rels",
            preg_replace('/<Relationship [^>]*notesSlide[^>]*\/>/', '', $rels));
        $types = (str_replace('</Types>',
            "<Override PartName=\"/ppt/slides/slide$num.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.presentationml.slide+xml\"/></Types>", $types));
        $pr = (str_replace('</Relationships>',
            "<Relationship Id=\"rId$num\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide\" Target=\"slides/slide$num.xml\"/></Relationships>", $pr));

        // Insert after the previous table slide (before Resource Request)
        $pres = new DOMDocument();
        $pres->loadXML($main);
        $ids = $pres->getElementsByTagName('sldId');
        $new = $pres->createElementNS('http://schemas.openxmlformats.org/presentationml/2006/main', 'p:sldId');
        $new->setAttribute('id', (string)(5000 + $pi));
        $new->setAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'r:id', "rId$num");
        $ref = $ids->item(2 + $pi);
        $ref->parentNode->insertBefore($new, $ref);
        $main = $pres->saveXML();
    }
    if (empty($_POST['resource'])) {
        if (preg_match('/<Relationship [^>]*Id="(rId\d+)"[^>]*Target="slides\/slide4\.xml"[^>]*\/>|<Relationship [^>]*Target="slides\/slide4\.xml"[^>]*Id="(rId\d+)"[^>]*\/>/', $pr, $m)) {
            $rid = $m[2] ?? $m[1];
            $pr = str_replace($m[0], '', $pr);
            $main = preg_replace('/<p:sldId [^>]*r:id="' . $rid . '"[^>]*\/>/', '', $main);
            $types = preg_replace('/<Override [^>]*slide4\.xml"[^>]*\/>/', '', $types);
            $zip->deleteName('ppt/slides/slide4.xml');
            $zip->deleteName('ppt/slides/_rels/slide4.xml.rels');
            // Drop the matching agenda line
            $zip->addFromString('ppt/slides/slide2.xml', preg_replace('/<a:p>(?:(?!<\/a:p>).)*?Resource Request.*?<\/a:p>/s', '', $zip->getFromName('ppt/slides/slide2.xml')));
        }
    }
    $zip->addFromString('[Content_Types].xml', $types);
    $zip->addFromString('ppt/_rels/presentation.xml.rels', $pr);
    $zip->addFromString('ppt/presentation.xml', $main);
    $zip->close();

    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.presentationml.presentation');
    header('Content-Disposition: attachment; filename="IT_Project_Update_' . date('Ymd') . '.pptx"');
    header('Content-Length: ' . filesize($tmp));
    readfile($tmp);
    unlink($tmp);
} catch (Throwable $e) {
    error_log($e->getMessage());
    http_response_code(500);
    // Shows the real reason while you are setting this up (you must be logged in to reach this)
    echo 'PPT export failed: ' . htmlspecialchars($e->getMessage());
}

function show_filter_page(array $projects, array $cols): void {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
    $q = intdiv((int)date('n') - 1, 3);
    $from = sprintf('%d-%02d-01', date('Y'), $q * 3 + 1);
    $to = date('Y-m-t', strtotime(sprintf('%d-%02d-01', date('Y'), $q * 3 + 3)));
    $on = ['no','name','status','progress','priority','prev','cur'];
?>
<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Export PPT — ITPMS</title>
<link rel="stylesheet" href="assets/css/dashboard.css?v=<?= @filemtime(__DIR__ . '/assets/css/dashboard.css') ?>">
</head><body class="export-page">
<?php $modal = isset($_GET['modal']);
$chip = fn($cls, $name, $val, $text, $checked) => '<label class="chip"><input type="checkbox" class="' . $cls . '"' . ($name ? ' name="' . $name . '"' : '') . ' value="' . $val . '"' . ($checked ? ' checked' : '') . '><span>' . $text . '</span></label>'; ?>
<form method="post" action="export_pptx.php">
<header><div><h2>Export PowerPoint report</h2><p>Choose the projects and what appears on the slides</p></div>
  <?php if ($modal): ?><button type="button" class="x" aria-label="Close" onclick="parent.closeExportModal()">×</button><?php endif; ?></header>
<main>
<section><h3>Filter projects</h3>
  <div class="row">Started from <input type="date" name="from" id="from" value="<?= $from ?>"> to <input type="date" name="to" id="to" value="<?= $to ?>">
    <label><input type="checkbox" id="nodate" checked> Include no start date</label></div>
  <div class="row"><?php foreach (['Not Started','Onhold','Ongoing','Completed','Cancelled'] as $s) echo $chip('fs', '', $s, $s === 'Onhold' ? 'On Hold' : $s, $s !== 'Cancelled'); ?></div>
  <div class="row"><?php foreach (['Low','Medium','High','Critical'] as $s) echo $chip('fp', '', $s, $s, true); ?></div>
</section>
<section><h3>Projects</h3>
  <div class="row"><label><input type="checkbox" id="all" checked> Select all shown</label></div>
  <div id="list">
  <?php foreach ($projects as $p): ?>
    <label class="item" data-s="<?= $e($p['status']) ?>" data-p="<?= $e($p['priority']) ?>" data-d="<?= $e($p['start_date']) ?>">
      <input type="checkbox" name="ids[]" value="<?= $e($p['id']) ?>" checked>
      <b><?= $e($p['name']) ?></b><small><?= $e($p['start_date'] ?: 'no start date') ?></small>
      <span class="tag <?= $e(str_replace(' ', '', $p['status'])) ?>"><?= $e($p['status'] === 'Onhold' ? 'On Hold' : $p['status']) ?></span></label>
  <?php endforeach; ?>
  </div>
</section>
<section><h3>Columns to display</h3>
  <div class="row"><?php foreach ($cols as $k => $c) echo $chip('col', 'cols[]', $k, $c[0], in_array($k, $on)); ?></div>
  <label><input type="checkbox" name="resource" value="1" checked> Include Resource Request slide</label>
</section>
</main>
<footer><span class="note"><b id="count">0</b> projects selected</span>
  <?php if ($modal): ?><button type="button" class="btn btn-ghost" onclick="parent.closeExportModal()">Cancel</button>
  <?php else: ?><a class="btn btn-ghost" href="index.php">Back</a><?php endif; ?>
  <button class="btn btn-primary" type="submit" id="go">Download PPT</button></footer>
</form>
<script>
const $$ = s => [...document.querySelectorAll(s)];
const rows = $$('#list .item'), all = document.getElementById('all');
const count = () => {
  const n = $$('#list input:checked:not(:disabled)').length;
  document.getElementById('count').textContent = n;
  document.getElementById('go').disabled = !n;
};
document.addEventListener('keydown', e => { if (e.key === 'Escape' && parent !== window) parent.closeExportModal(); });
function apply() {
  const s = $$('.fs:checked').map(x => x.value), p = $$('.fp:checked').map(x => x.value);
  const from = document.getElementById('from').value, to = document.getElementById('to').value;
  rows.forEach(r => {
    const d = r.dataset.d;
    const ok = s.includes(r.dataset.s) && p.includes(r.dataset.p) &&
      (d ? (!from || d >= from) && (!to || d <= to) : document.getElementById('nodate').checked);
    r.style.display = ok ? '' : 'none';
    r.firstElementChild.disabled = !ok; // hidden projects are not exported
  });
  count();
}
$$('#from,#to,#nodate,.fs,.fp').forEach(x => x.addEventListener('change', apply));
all.addEventListener('change', () => { rows.forEach(r => r.firstElementChild.checked = all.checked); count(); });
document.getElementById('list').addEventListener('change', count);
apply();
</script></body></html>
<?php }