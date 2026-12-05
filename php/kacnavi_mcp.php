<?php
/**
 * Kurage AfterCare Navi（kacnavi）— MCP サーバー（stdio・1ファイル・依存なし・2026-12-05）。
 *
 * Claude Code / Claude Desktop / Codex などの AI から、画面と同じ「死亡後の手続き」の絞り込みを呼ぶ。
 *   - aftercare_conditions … えらべる故人の状況（条件）の一覧（id・ことば・分類）と、データの時点
 *   - aftercare_check      … 故人の状況（条件の id か、ふつうの文）から、当てはまる手続きを期限の順に
 *                            （期限・窓口・届け出る人・費用・出さなくてよい場合・根拠の条文の名前）。画面の絞り込みと同じ pick()
 *   - aftercare_procedure  … 手続き1件のくわしい中身（数え始める日・持っていくもの・なぜ要るか・根拠の条文の本文と e-Gov のリンク）
 * 決まりは同じフォルダの kacnavi.php の pick()・conditions_from_text() と kacnavi_data/kacnavi.sqlite をそのまま読む（2か所に書かない）。
 * データベースは読むだけ。ネットワークにも出ない。入力（故人の状況）はどこにも保存しない。法律・税務の助言ではない。
 *
 * 登録（Claude Code）:
 *   claude mcp add kacnavi -- php /path/to/kacnavi_mcp.php
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('KACNAVI_AS_LIBRARY', true);
$_SERVER['PATH_INFO'] = '';
ob_start();
require __DIR__ . '/kacnavi.php';
ob_end_clean();
if (!isset($db) || !($db instanceof PDO)) { fwrite(STDERR, "kacnavi_data/kacnavi.sqlite を開けません\n"); exit(1); }
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

const KA_NOTE = '期限は e-Gov法令検索の条文で確かめたもの。法律・税務の助言ではない。窓口の受付時間や金額は市区町村ごとに違うので、窓口で確かめる。';

function ka_valid(PDO $db): array { return array_column($db->query('SELECT id FROM conditions')->fetchAll(), 'id'); }
function ka_conditions(array $a): array
{
    global $db, $META;
    $rows = [];
    foreach ($db->query('SELECT id, label, cat FROM conditions ORDER BY sort') as $c) { $rows[] = ['id' => $c['id'], 'label' => $c['label'], 'category' => $c['cat']]; }
    return ['conditions' => $rows, 'procedures_total' => (int)$META['n_procedures'], 'asof' => $META['asof'],
        'note' => 'aftercare_check の conditions にこの id を並べる。当てはまる状況が分からないときは text にふつうの文で書いてもよい（辞書の照合で拾う）。'];
}
function ka_check(array $a): array
{
    global $db, $META, $BASE;
    $valid = ka_valid($db);
    $sel = []; $unknown = [];
    foreach ((array)($a['conditions'] ?? []) as $c) { $c = trim((string)$c); if ($c === '') { continue; } if (in_array($c, $valid, true)) { $sel[] = $c; } else { $unknown[] = $c; } }
    $text = trim((string)($a['text'] ?? ''));
    $fromText = $text !== '' ? conditions_from_text($db, mb_substr($text, 0, 2000)) : [];
    $sel = array_values(array_unique(array_merge($sel, $fromText)));
    $g = []; foreach ($db->query('SELECT id, name FROM groups') as $r) { $g[$r['id']] = $r['name']; }
    $rows = [];
    foreach (pick($db, $sel) as $p) {
        $rows[] = ['id' => $p['id'], 'name' => $p['name'], 'when' => $g[$p['grp']] ?? $p['grp'], 'deadline' => $p['dl_text'], 'where' => $p['where_txt'],
            'who' => $p['who'], 'fee' => $p['fee'], 'everyone' => (bool)$p['_everyone'],
            'maybe_unneeded' => (bool)$p['_maybe_unneeded'] ? ($p['unneeded_text'] ?: true) : false,
            'law' => array_map(fn($l) => $l['name'] . ' ' . $l['article'] . '条', jd($p['law'])), 'page' => $BASE . '/p/' . rawurlencode($p['id'])];
    }
    return ['conditions' => $sel, 'picked_from_text' => $fromText, 'unknown_conditions' => $unknown ?: null, 'count' => count($rows), 'procedures' => $rows, 'asof' => $META['asof'],
        'note' => ($sel ? '' : '状況を1つもえらんでいないので、全部の手続きを返した。') . 'maybe_unneeded は消さずに「出さなくてよい場合がある」と印をつけたもの。' . KA_NOTE];
}
function ka_procedure(array $a): array
{
    global $db, $META, $BASE;
    $st = $db->prepare('SELECT * FROM procedures WHERE id = ?'); $st->execute([(string)($a['id'] ?? '')]); $p = $st->fetch();
    if (!$p) { throw new InvalidArgumentException('その手続きはありません（aftercare_check の id）'); }
    $laws = [];
    foreach (jd($p['law']) as $l) {
        $st = $db->prepare('SELECT * FROM law_articles WHERE law = ? AND article = ?'); $st->execute([$l['name'], $l['article']]); $ar = $st->fetch();
        $st = $db->prepare('SELECT url, enforcement FROM laws WHERE name = ?'); $st->execute([$l['name']]); $lw = $st->fetch();
        $laws[] = ['law' => $l['name'], 'article' => $ar ? $ar['title'] : $l['article'] . '条', 'caption' => $ar['caption'] ?? null,
            'text' => $ar ? preg_replace('/\s+/u', ' ', $ar['text']) : null, 'egov' => $lw['url'] ?? null, 'enforcement' => $lw['enforcement'] ?? null];
    }
    return ['id' => $p['id'], 'name' => $p['name'], 'deadline' => $p['dl_text'], 'count_from' => $p['dl_from'], 'where' => $p['where_txt'], 'who' => $p['who'], 'fee' => $p['fee'],
        'why' => preg_replace('/\*\*/u', '', (string)$p['why']), 'documents' => jd($p['docs']), 'not_needed_when' => $p['unneeded_text'], 'law' => $laws,
        'page' => $BASE . '/p/' . rawurlencode($p['id']), 'asof' => $META['asof'], 'note' => KA_NOTE];
}

$TOOLS = [
    ['name' => 'aftercare_conditions', 'description' => 'えらべる故人の状況（条件）の一覧。保険（国民健康保険・後期高齢者医療・勤め先の健康保険）、年金、世帯主だったか、持ち家・山林・農地・車、事業をしていたかなど。aftercare_check に渡す id。',
        'inputSchema' => ['type' => 'object', 'properties' => new stdClass()]],
    ['name' => 'aftercare_check', 'description' => '身内が亡くなったあとの手続きを、故人の状況から当てはまるものだけ期限の順に返す（全48件から絞る）。期限・窓口・届け出る人・費用・出さなくてよい場合・根拠の条文の名前。状況は条件の id か、ふつうの文（例「75歳の父、持ち家あり、年金をもらっていた」）で渡す。',
        'inputSchema' => ['type' => 'object', 'properties' => [
            'conditions' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'aftercare_conditions の id の並び'],
            'text' => ['type' => 'string', 'description' => '故人の状況をふつうの文で（辞書の照合で条件を拾う。名前や住所は書かなくてよい）']]]],
    ['name' => 'aftercare_procedure', 'description' => '手続き1件のくわしい中身。期限と数え始める日、窓口、持っていくもの、なぜ要るか、出さなくてよい場合、根拠の条文の本文と e-Gov法令検索のリンク。',
        'inputSchema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string', 'description' => 'aftercare_check の id']], 'required' => ['id']]],
];
$FN = ['aftercare_conditions' => 'ka_conditions', 'aftercare_check' => 'ka_check', 'aftercare_procedure' => 'ka_procedure'];

function ka_send(array $o): void { fwrite(STDOUT, json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { ka_send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]); continue; }
    $id = $m['id'] ?? null; $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }
    if ($method === 'initialize') {
        ka_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'kacnavi', 'version' => '1.0.0'],
            'instructions' => 'Kurage AfterCare Navi（身内が亡くなったあとの手続きを、故人の状況から当てはまるものだけ期限の順に並べる）の決まりを使う窓口です。ご遺族に渡す手続きの一覧や、葬儀・相続の相談のあとにお渡しする案内の下書きを作る、といった使い方をします。期限・窓口・根拠の条文は返ってきた値をそのまま使い、推測で補ったり書き換えたりしないでください。法律・税務の助言ではないこと、窓口の受付時間や金額は市区町村で確かめることを添えてください。何も書き換えず、入力も保存しません。']]);
    } elseif ($method === 'ping') {
        ka_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);
    } elseif ($method === 'tools/list') {
        ka_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $TOOLS]]);
    } elseif ($method === 'tools/call') {
        $name = (string)($m['params']['name'] ?? ''); $args = (array)($m['params']['arguments'] ?? []);
        if (!isset($FN[$name])) { ka_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]]); continue; }
        try { $text = json_encode(($FN[$name])($args), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); $err = false; }
        catch (InvalidArgumentException | TypeError | PDOException $e) { $text = $e->getMessage(); $err = true; }
        ka_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $err]]);
    } else {
        ka_send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found: ' . $method]]);
    }
}
