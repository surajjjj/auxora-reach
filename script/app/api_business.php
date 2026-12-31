<?php
/** Business panel API. Each function gets the request body and the signed-in user. */

function days_of(array $b): int { return in_array((int) ($b['days'] ?? 30), [7, 30, 90, 365], true) ? (int) ($b['days'] ?? 30) : 30; }
function connected(): array
{
    $wa = setting('wa_provider', 'meta') === 'aisensy' ? setting('aisensy_key') !== '' : setting('meta_token') !== '' && setting('meta_phone_id') !== '';
    return is_demo() ? ['store' => true, 'mail' => true, 'whatsapp' => true, 'worker' => true] : ['store' => setting('synced_at') . setting('woo_synced_at') !== '', 'mail' => setting('smtp_host') !== '' && setting('from_email') . setting('smtp_user') !== '', 'whatsapp' => $wa, 'worker' => (int) conf('worker_at', '0') > time() - 900];
}
function b_overview(array $b, array $u): array
{
    $n = days_of($b); $from = date('Y-m-d', time() - ($n - 1) * 86400); $prev = date('Y-m-d', time() - (2 * $n - 1) * 86400);
    $sum = fn(string $a, string $z) => row("SELECT COUNT(*) sent, COALESCE(SUM(channel='mail'),0) mail, COALESCE(SUM(channel='wa'),0) wa, COALESCE(SUM(delivered_at IS NOT NULL),0) delivered, COALESCE(SUM(read_at IS NOT NULL),0) seen, COALESCE(SUM(clicked_at IS NOT NULL),0) clicked FROM queue WHERE status='sent' AND sent_at>=? AND sent_at<?", [$a, $z]);
    $tom = date('Y-m-d', time() + 86400); $res = results("status='sent'", [], $from);
    $sales = row("SELECT COUNT(*) orders, COALESCE(SUM(amount),0) amount FROM orders WHERE at>=? AND state NOT IN('returned','cancelled','refund')", [$from]);
    $fmt = $n > 90 ? 7 : 10; // months for a year, days otherwise
    return ['days' => $n, 'now' => $sum($from, $tom), 'before' => $sum($prev, $from), 'result' => $res, 'sales' => $sales,
        'contacts' => row('SELECT COUNT(*) total, COALESCE(SUM(at>=?),0) fresh, COALESCE(SUM(at>=? AND at<?),0) fresh_before, COALESCE(SUM(' . reach_where('mail') . '),0) mail, COALESCE(SUM(' . reach_where('wa') . '),0) wa FROM contacts', [$from, $prev, $from]),
        'series' => rows("SELECT substr(sent_at,1,$fmt) d, SUM(channel='mail') mail, SUM(channel='wa') wa FROM queue WHERE status='sent' AND sent_at>=? GROUP BY d ORDER BY d", [$from]),
        'growth' => rows("SELECT substr(at,1,$fmt) d, COUNT(*) n FROM contacts WHERE at>=? GROUP BY d ORDER BY d", [$from]),
        'sources' => rows('SELECT source k, COUNT(*) n FROM contacts GROUP BY source ORDER BY n DESC LIMIT 7'),
        'failed' => (int) val("SELECT COUNT(*) FROM queue WHERE status='failed' AND at>=?", [$from]), 'waiting' => (int) val("SELECT COUNT(*) FROM queue WHERE status='pending'"), 'unread' => (int) val("SELECT COUNT(*) FROM messages WHERE dir='in' AND seen=0"),
        'connected' => connected(), 'paused' => setting('paused') === '1', 'sync_error' => setting('sync_error'), 'activity' => rows('SELECT at,who,what FROM activity ORDER BY id DESC LIMIT 6'),
        'next' => rows("SELECT id,name,channel,send_at,repeat,total FROM campaigns WHERE status='scheduled' ORDER BY send_at LIMIT 5"),
        'setup' => ['contacts' => (bool) val('SELECT 1 FROM contacts LIMIT 1'), 'channel' => connected()['mail'] || connected()['whatsapp'], 'sent' => (bool) val("SELECT 1 FROM queue WHERE status='sent' LIMIT 1")]];
}
function b_analytics(array $b, array $u): array
{
    $n = days_of($b); $from = date('Y-m-d', time() - ($n - 1) * 86400);
    $f = row("SELECT COUNT(*) sent, COALESCE(SUM(channel='wa'),0) wa, COALESCE(SUM(channel='mail'),0) mail, COALESCE(SUM(channel='wa' AND delivered_at IS NOT NULL),0) delivered, COALESCE(SUM(channel='wa' AND read_at IS NOT NULL),0) seen, COALESCE(SUM(channel='mail' AND clicked_at IS NOT NULL),0) clicked FROM queue WHERE status='sent' AND sent_at>=?", [$from]);
    $list = [];
    foreach (rows("SELECT id,name,channel,status,total FROM campaigns WHERE status<>'draft' AND at>=? ORDER BY id DESC LIMIT 40", [$from]) as $k) $list[] = $k + ['type' => 'Campaign'] + message_stats('campaign_id=?', [$k['id']]);
    foreach (rows('SELECT id,name,channel,enabled FROM automations') as $a) $list[] = $a + ['type' => 'Automation'] + message_stats('auto_id=? AND at>=?', [$a['id'], $from]);
    // Repeat rate: of the people who first ordered in a month, how many ordered again within 1, 2, 3 months
    $co = rows("SELECT substr(c.first_at,1,7) m, COUNT(DISTINCT c.id) n, " . implode(',', array_map(fn($i) => "COUNT(DISTINCT CASE WHEN o.at>c.first_at AND o.at<=datetime(c.first_at,'+" . ($i * 30) . " days') THEN c.id END) r$i", [1, 2, 3])) . " FROM contacts c JOIN orders o ON o.contact_id=c.id WHERE c.first_at>=? GROUP BY m ORDER BY m DESC LIMIT 8", [date('Y-m-01', strtotime('-8 months'))]);
    return ['funnel' => $f, 'list' => array_values(array_filter($list, fn($x) => $x['sent'] || $x['failed'])), 'cohorts' => $co, 'result' => results("status='sent'", [], $from),
        'hours' => rows("SELECT CAST(strftime('%w',at) AS INT) d, CAST(strftime('%H',at) AS INT) h, COUNT(*) n FROM orders WHERE at>=? GROUP BY d,h", [$from]),
        'products' => rows("SELECT product k, COUNT(*) n, SUM(amount) amount FROM orders WHERE at>=? AND product<>'' AND state NOT IN('returned','cancelled','refund') GROUP BY product ORDER BY amount DESC LIMIT 8", [$from]),
        'cities' => rows("SELECT city k, COUNT(*) n FROM contacts WHERE city<>'' GROUP BY city COLLATE NOCASE ORDER BY n DESC LIMIT 8"),
        'states' => rows('SELECT state k, COUNT(*) n FROM orders WHERE at>=? GROUP BY state ORDER BY n DESC', [$from])];
}
function message_stats(string $w, array $p): array
{
    return row("SELECT COALESCE(SUM(status='sent'),0) sent, COALESCE(SUM(status='failed'),0) failed, COALESCE(SUM(delivered_at IS NOT NULL),0) delivered, COALESCE(SUM(read_at IS NOT NULL),0) seen, COALESCE(SUM(clicked_at IS NOT NULL),0) clicked FROM queue WHERE $w", $p) + ['result' => results($w, $p)];
}
/* ---------- contacts ---------- */
function b_segments(array $b, array $u): array
{
    $out = []; $cnt = fn(string $w) => row("SELECT COUNT(*) n, COALESCE(SUM(" . reach_where('mail') . "),0) mail, COALESCE(SUM(" . reach_where('wa') . "),0) wa FROM contacts WHERE $w");
    foreach (SEGMENTS as $k => $s) $out[] = ['key' => $k, 'label' => $s[0]] + $cnt(seg_where($k));
    foreach (rows('SELECT * FROM segments ORDER BY name') as $s) $out[] = ['key' => "s:{$s['id']}", 'label' => $s['name'], 'id' => (int) $s['id'], 'rules' => json_decode($s['rules'], true)] + $cnt(seg_where("s:{$s['id']}"));
    $tags = [];
    foreach (rows("SELECT tags, COUNT(*) n FROM contacts WHERE tags<>',' GROUP BY tags") as $t) foreach (array_filter(explode(',', $t['tags'])) as $x) $tags[$x] = ($tags[$x] ?? 0) + $t['n'];
    arsort($tags);
    return ['segments' => $out, 'tags' => array_map(fn($k, $n) => ['tag' => (string) $k, 'n' => $n], array_keys($tags), $tags), 'sources' => array_column(rows('SELECT DISTINCT source FROM contacts'), 'source')];
}
function b_save_segment(array $b, array $u): array
{
    if (trim($b['name'] ?? '') === '') throw new Fail('Give the segment a name');
    $r = array_values(array_filter((array) ($b['rules'] ?? []), fn($x) => trim((string) ($x['value'] ?? '')) !== '')); rules_where($r);
    if (!empty($b['id'])) q('UPDATE segments SET name=?, rules=? WHERE id=?', [trim($b['name']), json_encode($r), (int) $b['id']]); else insert('segments', ['name' => trim($b['name']), 'rules' => json_encode($r), 'at' => now()]);
    return ['ok' => true];
}
function b_count_rules(array $b, array $u): array { return ['count' => (int) val('SELECT COUNT(*) FROM contacts WHERE ' . rules_where((array) ($b['rules'] ?? [])))]; }
function b_delete_segment(array $b, array $u): array
{
    $k = 's:' . (int) $b['id'];
    if (val("SELECT 1 FROM campaigns WHERE segment=? AND status IN('draft','scheduled','running')", [$k])) throw new Fail('A campaign is using this segment');
    q('DELETE FROM segments WHERE id=?', [(int) $b['id']]); return ['ok' => true];
}
function contact_filter(array $b): array
{
    $w = seg_where(($b['segment'] ?? '') ?: 'all'); $p = [];
    if (($s = trim($b['search'] ?? '')) !== '') { $d = preg_replace('/\D/', '', $s); $w = "($w) AND (name LIKE ? OR email LIKE ? OR city LIKE ? OR last_order LIKE ? OR tags LIKE ?" . (strlen($d) > 3 ? ' OR phone LIKE ?' : '') . ')'; $p = array_fill(0, 5, "%$s%"); if (strlen($d) > 3) $p[] = "%$d%"; }
    if (in_array($b['reach'] ?? '', ['mail', 'wa'], true)) $w = "($w) AND " . reach_where($b['reach']);
    return [$w, $p];
}
function b_contacts(array $b, array $u): array
{
    [$w, $p] = contact_filter($b); $sort = ['new' => 'at DESC', 'last' => 'last_at DESC', 'spent' => 'spent DESC', 'orders' => 'valid_n DESC, spent DESC'][$b['sort'] ?? ''] ?? 'at DESC'; $pg = max(1, (int) ($b['page'] ?? 1));
    return ['total' => (int) val("SELECT COUNT(*) FROM contacts WHERE $w", $p), 'rows' => rows("SELECT * FROM contacts WHERE $w ORDER BY $sort, id DESC LIMIT 30 OFFSET " . (($pg - 1) * 30), $p)];
}
function b_contact(array $b, array $u): array
{
    $c = row('SELECT * FROM contacts WHERE id=?', [(int) $b['id']]) ?? throw new Fail('Contact not found', 404);
    return $c + ['orders' => rows('SELECT * FROM orders WHERE contact_id=? ORDER BY at DESC LIMIT 100', [$c['id']]), 'history' => rows('SELECT q.channel,q.status,q.error,q.read_at,q.delivered_at,q.clicked_at,COALESCE(q.sent_at,q.at) at,t.name FROM queue q LEFT JOIN templates t ON t.id=q.template_id WHERE contact_id=? ORDER BY q.id DESC LIMIT 40', [$c['id']])];
}
function b_add_contact(array $b, array $u): array
{
    if (phone_e164($b['phone'] ?? '') === '' && !filter_var(trim($b['email'] ?? ''), FILTER_VALIDATE_EMAIL)) throw new Fail('Enter a valid phone number or email');
    $r = save_contact(['source' => 'manual'] + $b); count_contacts(); return $r;
}
function b_save_contact(array $b, array $u): array
{
    $c = b_contact($b, $u); $tags = array_unique(array_filter(array_map('clean_tag', explode(',', (string) ($b['tags'] ?? '')))));
    q('UPDATE contacts SET name=?, city=?, notes=?, tags=?, mail_ok=?, wa_ok=?, mail_out=?, wa_out=? WHERE id=?', [mb_substr(trim($b['name'] ?? $c['name']), 0, 120), mb_substr(trim($b['city'] ?? $c['city']), 0, 80), mb_substr($b['notes'] ?? '', 0, 3000), ',' . implode(',', $tags) . ($tags ? ',' : ''), (int) (!empty($b['mail_ok']) && $c['email'] !== ''), (int) (!empty($b['wa_ok']) && $c['phone'] !== ''), (int) !empty($b['mail_out']), (int) !empty($b['wa_out']), $c['id']]);
    return b_contact($b, $u);
}
function b_delete_contact(array $b, array $u): array { q('DELETE FROM contacts WHERE id=?', [(int) $b['id']]); count_contacts(); note($u['name'], 'Deleted a contact'); return ['ok' => true]; }
/** Paste or CSV. Columns are found by name; a bare list of numbers or emails also works. */
function b_import(array $b, array $u): array
{
    set_time_limit(600);
    $text = isset($_FILES['file']) ? ($_FILES['file']['error'] ? throw new Fail('The upload failed. The file may be too large.') : file_get_contents($_FILES['file']['tmp_name'])) : (string) ($b['text'] ?? '');
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text); if (!mb_check_encoding($text, 'UTF-8')) $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    if (trim($text) === '') throw new Fail('There is nothing to import');
    $f = fopen('php://temp', 'r+'); fwrite($f, $text); rewind($f);
    $first = strtok($text, "\n"); $sep = substr_count($first, ';') > substr_count($first, ',') ? ';' : (str_contains($first, "\t") ? "\t" : ',');
    $names = ['name' => ['name', 'full name', 'first name', 'customer', 'customer name'], 'phone' => ['phone', 'mobile', 'number', 'phone number', 'mobile number', 'whatsapp', 'contact'], 'email' => ['email', 'e-mail', 'email address', 'mail'], 'city' => ['city', 'town'], 'tags' => ['tags', 'tag', 'group']];
    $head = fgetcsv($f, null, $sep, '"', ''); $low = array_map(fn($x) => strtolower(trim((string) $x)), $head); $map = [];
    foreach ($names as $k => $al) foreach ($low as $i => $x) if (in_array($x, $al, true)) { $map[$k] ??= $i; }
    if (!isset($map['phone']) && !isset($map['email'])) { $map = []; rewind($f); }
    $tag = clean_tag($b['tag'] ?? ''); $ok = !empty($b['consent']) && $b['consent'] !== 'false'; $n = $dup = $bad = 0; $full = false;
    db()->beginTransaction();
    while (($r = fgetcsv($f, null, $sep, '"', '')) !== false) {
        if ($r === [null]) continue;
        if ($map) $c = array_map(fn($i) => $r[$i] ?? '', $map);
        else { $c = []; foreach ($r as $x) { $x = trim((string) $x); if (str_contains($x, '@')) $c['email'] ??= $x; elseif (preg_match('/^[+()\d\s.-]{7,}$/', $x)) $c['phone'] ??= $x; elseif ($x !== '') $c['name'] ??= $x; } }
        $c['tags'] = trim(($c['tags'] ?? '') . ',' . $tag, ',');
        try { $x = save_contact($c + ['source' => 'import', 'mail_ok' => $ok, 'wa_ok' => $ok]); } catch (Fail) { $full = true; break; }
        if (!$x['id']) $bad++; elseif ($x['new']) $n++; else $dup++;
    }
    db()->commit(); count_contacts(); note($u['name'], "Imported $n new contacts" . ($ok ? ', permission confirmed' : ''));
    return ['added' => $n, 'updated' => $dup, 'invalid' => $bad, 'full' => $full];
}
function b_export(array $b, array $u): never
{
    [$w, $p] = contact_filter($b); header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="contacts.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); $k = ['name', 'phone', 'email', 'city', 'source', 'tags', 'valid_n', 'spent', 'last_at', 'mail_ok', 'wa_ok'];
    fputcsv($o, ['Name', 'Phone', 'Email', 'City', 'Source', 'Tags', 'Orders', 'Spent', 'Last order', 'Mail permission', 'WhatsApp permission'], ',', '"', '');
    foreach (q("SELECT * FROM contacts WHERE $w ORDER BY id", $p) as $r) fputcsv($o, array_map(fn($x) => csv_cell($x === 'tags' ? trim($r[$x], ',') : $r[$x]), $k), ',', '"', '');
    note($u['name'], 'Exported contacts'); exit;
}
/* ---------- capture forms ---------- */
function b_forms(array $b, array $u): array { return array_map(fn($f) => $f + ['url' => base_url() . '/f/' . Ws::$id . '-' . $f['id'], 'embed' => '<script async src="' . base_url() . '/w/' . Ws::$id . '-' . $f['id'] . '"></script>'], rows('SELECT * FROM forms ORDER BY id DESC')); }
function b_save_form(array $b, array $u): array
{
    foreach (['title' => 'title', 'button' => 'button text', 'consent' => 'permission text'] as $k => $l) if (trim($b[$k] ?? '') === '') throw new Fail("Add the $l");
    $d = ['title' => mb_substr(trim($b['title']), 0, 120), 'intro' => mb_substr(trim($b['intro'] ?? ''), 0, 300), 'button' => mb_substr(trim($b['button']), 0, 40), 'thanks' => mb_substr(trim($b['thanks'] ?? '') ?: 'Thank you!', 0, 200), 'consent' => mb_substr(trim($b['consent']), 0, 300), 'color' => preg_match('/^#[0-9a-f]{6}$/i', $b['color'] ?? '') ? $b['color'] : '#2b59e8', 'tag' => clean_tag($b['tag'] ?? ''), 'ask_email' => (int) !empty($b['ask_email']), 'ask_city' => (int) !empty($b['ask_city']), 'active' => (int) !empty($b['active'])];
    if (!empty($b['id'])) q('UPDATE forms SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($d))) . ' WHERE id=?', [...array_values($d), (int) $b['id']]); else insert('forms', $d + ['at' => now()]);
    return ['ok' => true];
}
function b_delete_form(array $b, array $u): array { q('DELETE FROM forms WHERE id=?', [(int) $b['id']]); return ['ok' => true]; }
/* ---------- templates and media ---------- */
function b_templates(array $b, array $u): array { return array_map(function ($t) { $t['wa_params'] = json_decode($t['wa_params'], true) ?: []; $m = media($t['media_id']); $t['media'] = $m ? ['file' => $m['file'], 'mime' => $m['mime'], 'orig' => $m['orig']] : null; return $t; }, rows('SELECT * FROM templates ORDER BY channel, id DESC')); }
function b_save_template(array $b, array $u): array
{
    if (!in_array($b['channel'] ?? '', ['mail', 'wa'], true)) throw new Fail('Choose mail or WhatsApp');
    if (trim($b['name'] ?? '') === '' || trim($b['body'] ?? '') === '') throw new Fail('Add a name and a message');
    if ($b['channel'] === 'mail' && trim($b['subject'] ?? '') === '') throw new Fail('Add a subject');
    if (mb_strlen($b['body']) > ($b['channel'] === 'wa' ? 1024 : 20000)) throw new Fail('The message is too long');
    $url = trim($b['button_url'] ?? ''); if ($url !== '' && $url !== '{review}' && !preg_match('#^https://#', $url)) throw new Fail('The button link must start with https://');
    if (!empty($b['media_id']) && !media($b['media_id'])) throw new Fail('That image or video was deleted');
    $pr = $b['wa_params'] ?? []; if (is_string($pr)) $pr = json_decode($pr, true) ?: []; $wn = trim($b['wa_name'] ?? '');
    $d = ['name' => mb_substr(trim($b['name']), 0, 100), 'channel' => $b['channel'], 'kind' => ($b['kind'] ?? '') === 'utility' ? 'utility' : 'marketing', 'subject' => mb_substr(trim($b['subject'] ?? ''), 0, 200), 'body' => trim($b['body']), 'button_text' => mb_substr(trim($b['button_text'] ?? ''), 0, 25), 'button_url' => $url, 'media_id' => ($b['media_id'] ?? 0) ?: null, 'wa_name' => $wn, 'wa_lang' => preg_match('/^[a-z]{2,3}(_[A-Z]{2})?$/', $b['wa_lang'] ?? '') ? $b['wa_lang'] : 'en', 'wa_params' => json_encode(array_values(array_map('strval', $pr)), JSON_UNESCAPED_UNICODE)];
    if (!empty($b['id'])) {
        $old = row('SELECT * FROM templates WHERE id=?', [(int) $b['id']]) ?? throw new Fail('Template not found', 404);
        if ($old['body'] !== $d['body'] && $old['wa_status'] === 'APPROVED' && $d['wa_name'] === $old['wa_name']) throw new Fail('WhatsApp approved this exact text. Save the change as a new template.');
        if ($old['wa_name'] !== $wn) q("UPDATE templates SET wa_status='' WHERE id=?", [$old['id']]);
        q('UPDATE templates SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($d))) . ' WHERE id=?', [...array_values($d), $old['id']]); $id = (int) $old['id'];
    } else $id = insert('templates', $d + ['at' => now()]);
    note($u['name'], "Saved template \"{$d['name']}\""); return ['id' => $id];
}
function b_delete_template(array $b, array $u): array
{
    $i = (int) $b['id']; if (val("SELECT 1 FROM automations WHERE template_id=? UNION SELECT 1 FROM campaigns WHERE template_id=? AND status IN('draft','scheduled','running')", [$i, $i])) throw new Fail('An automation or campaign is using this template');
    q('DELETE FROM templates WHERE id=?', [$i]); return ['ok' => true];
}
/** Sends the text to WhatsApp for approval (Cloud API only). */
function b_submit_template(array $b, array $u): array
{
    if (setting('wa_provider', 'meta') !== 'meta') throw new Fail('With AiSensy, submit templates in the AiSensy dashboard');
    $t = row("SELECT * FROM templates WHERE id=? AND channel='wa'", [(int) $b['id']]) ?? throw new Fail('Template not found', 404);
    if ($t['media_id']) throw new Fail('Create templates with an image or video in WhatsApp Manager, then press Sync');
    $name = $t['wa_name'] ?: trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($t['name'])), '_') . '_' . $t['id']; $ex = array_map(fn($p) => fill((string) $p, sample()) ?: 'Example', json_decode($t['wa_params'], true) ?: []);
    preg_match_all('/\{\{(\d+)\}\}/', $t['body'], $m); if (count(array_unique($m[1])) !== count($ex)) throw new Fail('Choose a value for every {{number}} in the text');
    $parts = [['type' => 'BODY', 'text' => $t['body']] + ($ex ? ['example' => ['body_text' => [$ex]]] : [])];
    if ($t['button_text'] !== '') $parts[] = ['type' => 'BUTTONS', 'buttons' => [$t['button_url'] ? ['type' => 'URL', 'text' => $t['button_text'], 'url' => $t['button_url']] : ['type' => 'QUICK_REPLY', 'text' => $t['button_text']]]];
    $r = meta_api('POST', setting('meta_waba_id') . '/message_templates', ['name' => $name, 'language' => $t['wa_lang'], 'category' => strtoupper($t['kind']), 'components' => $parts]);
    q('UPDATE templates SET wa_name=?, wa_status=? WHERE id=?', [$name, $r['status'] ?? 'PENDING', $t['id']]); return ['status' => $r['status'] ?? 'PENDING'];
}
function b_sync_templates(array $b, array $u): array
{
    if (setting('wa_provider', 'meta') !== 'meta') throw new Fail('Sync works with the WhatsApp Cloud API');
    $n = 0;
    foreach (meta_api('GET', setting('meta_waba_id') . '/message_templates?fields=name,status,language,category,components&limit=200')['data'] ?? [] as $x) {
        $body = ''; $bt = $bu = ''; foreach ($x['components'] ?? [] as $c) { if ($c['type'] === 'BODY') $body = $c['text'] ?? ''; if ($c['type'] === 'BUTTONS') { $bt = $c['buttons'][0]['text'] ?? ''; $bu = $c['buttons'][0]['url'] ?? ''; } }
        preg_match_all('/\{\{(\d+)\}\}/', $body, $m); $need = count(array_unique($m[1])); $old = row("SELECT * FROM templates WHERE wa_name=? AND wa_lang=?", [$x['name'], $x['language']]);
        if ($old) q('UPDATE templates SET wa_status=?, body=?, kind=? WHERE id=?', [$x['status'], $body ?: $old['body'], strtolower($x['category']) === 'utility' ? 'utility' : 'marketing', $old['id']]);
        elseif ($body !== '') insert('templates', ['name' => ucfirst(str_replace('_', ' ', $x['name'])), 'channel' => 'wa', 'kind' => strtolower($x['category']) === 'utility' ? 'utility' : 'marketing', 'body' => $body, 'button_text' => $bt, 'button_url' => str_contains($bu, '{{') ? '' : $bu, 'wa_name' => $x['name'], 'wa_lang' => $x['language'], 'wa_status' => $x['status'], 'wa_params' => json_encode(array_slice(['{name}', '{product}', '{order}', '{amount}', '{city}'], 0, $need)), 'at' => now()]);
        $n++;
    }
    return ['count' => $n];
}
function sample(): array { return ['id' => 0, 'name' => 'Asha', 'phone' => '', 'email' => '', 'city' => 'Pune', 'last_product' => 'Classic Gift Box', 'last_order' => '#1042', 'last_amount' => 1450, 'last_at' => date('Y-m-d H:i:s', time() - 50 * 86400), 'at' => now()]; }
function b_preview(array $b, array $u): array
{
    $t = $b + ['subject' => '', 'body' => '', 'button_text' => '', 'button_url' => '', 'media_id' => null];
    if (($b['channel'] ?? '') === 'mail') { $m = mail_parts($t, sample()); return ['subject' => $m['subject'], 'html' => $m['html']]; }
    $x = (string) $t['body']; foreach ((array) ($b['wa_params'] ?? []) as $i => $v) $x = str_replace('{{' . ($i + 1) . '}}', fill((string) $v, sample()), $x);
    return ['text' => $x];
}
function b_test(array $b, array $u): array
{
    need_plan('mail'); too_many('test:' . Ws::$id, 30, 3600); attempt('test:' . Ws::$id);
    $t = row('SELECT * FROM templates WHERE id=?', [(int) $b['template_id']]) ?? throw new Fail('Template not found', 404); $to = trim($b['to'] ?? ''); $c = ['name' => $u['name']] + sample();
    if ($t['channel'] === 'mail') { if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new Fail('Enter a valid email'); $c['email'] = $to; }
    else { $c['phone'] = phone_e164($to) ?: throw new Fail('Enter a valid phone number'); wa_ready_template($t); }
    ready($t['channel']); send_to($t['channel'], $t, $c); count_use($t['channel']); note($u['name'], "Sent a test of \"{$t['name']}\""); return ['ok' => true];
}
function b_media(array $b, array $u): array { return rows('SELECT * FROM media ORDER BY id DESC'); }
function b_upload(array $b, array $u): array
{
    $f = $_FILES['file'] ?? throw new Fail('No file received'); if ($f['error']) throw new Fail('The upload failed. The file may be too large.');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']); $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'video/mp4' => 'mp4'][$mime] ?? throw new Fail('Use a JPG, PNG or MP4 file');
    $max = $ext === 'mp4' ? 16 : 5; if ($f['size'] > $max * 1048576) throw new Fail("The file must be under $max MB");
    if ((int) val('SELECT COALESCE(SUM(size),0) FROM media') + $f['size'] > 1048576 * (int) conf('media_mb', '500')) throw new Fail('Your media library is full');
    $dir = substr(sign('media:' . Ws::$id), 0, 16); if (!is_dir(ROOT . "/public/media/$dir")) mkdir(ROOT . "/public/media/$dir", 0755, true); $n = "$dir/" . bin2hex(random_bytes(10)) . ".$ext";
    if (!move_uploaded_file($f['tmp_name'], ROOT . "/public/media/$n")) throw new Fail('The file could not be saved', 500); chmod(ROOT . "/public/media/$n", 0644);
    return ['id' => insert('media', ['file' => $n, 'orig' => preg_replace('/[^\w .-]/u', '', $f['name']) ?: "file.$ext", 'mime' => $mime, 'size' => $f['size'], 'at' => now()])];
}
function b_delete_media(array $b, array $u): array
{
    if (val('SELECT 1 FROM templates WHERE media_id=?', [(int) $b['id']])) throw new Fail('A template is using this file');
    if ($m = media($b['id'])) { @unlink(ROOT . '/public/media/' . $m['file']); q('DELETE FROM media WHERE id=?', [$m['id']]); } return ['ok' => true];
}
/* ---------- campaigns ---------- */
function b_campaigns(array $b, array $u): array { return array_map(fn($k) => $k + ['label' => seg_label($k['segment'])], rows("SELECT k.*, t.name template, (SELECT COUNT(*) FROM queue WHERE campaign_id=k.id AND status='sent') sent, (SELECT COUNT(*) FROM queue WHERE campaign_id=k.id AND status='failed') failed, (SELECT COUNT(*) FROM queue WHERE campaign_id=k.id AND read_at IS NOT NULL) seen, (SELECT error FROM queue WHERE campaign_id=k.id AND status='failed' LIMIT 1) why FROM campaigns k LEFT JOIN templates t ON t.id=k.template_id ORDER BY k.id DESC LIMIT 100")); }
function b_reach(array $b, array $u): array
{
    $ch = ($b['channel'] ?? '') === 'wa' ? 'wa' : 'mail'; $kind = !empty($b['template_id']) ? (string) val('SELECT kind FROM templates WHERE id=?', [(int) $b['template_id']]) : 'marketing'; $w = seg_where($b['segment'] ?? 'all');
    return ['count' => (int) val("SELECT COUNT(*) FROM contacts WHERE ($w) AND " . reach_where($ch, $kind)), 'all' => (int) val("SELECT COUNT(*) FROM contacts WHERE $w"), 'per_day' => (int) setting("{$ch}_day", $ch === 'mail' ? '50' : '250'), 'left' => min(9999999, max(0, plan_of(Ws::$row)[$ch] - month_used($ch)))];
}
function b_save_campaign(array $b, array $u): array
{
    $t = row('SELECT * FROM templates WHERE id=?', [(int) ($b['template_id'] ?? 0)]) ?? throw new Fail('Choose a template'); if (trim($b['name'] ?? '') === '') throw new Fail('Give the campaign a name');
    $r = b_reach(['segment' => $b['segment'] ?? 'all', 'channel' => $t['channel'], 'template_id' => $t['id']], $u);
    $id = insert('campaigns', ['name' => mb_substr(trim($b['name']), 0, 100), 'channel' => $t['channel'], 'template_id' => $t['id'], 'segment' => $b['segment'] ?? 'all', 'status' => 'draft', 'total' => $r['count'], 'by_whom' => $u['name'], 'at' => now()]);
    return ['id' => $id, 'count' => $r['count'], 'days_needed' => (int) ceil($r['count'] / max(1, $r['per_day'])), 'subject' => $t['subject'], 'text' => $t['body']];
}
function b_send_campaign(array $b, array $u): array
{
    $k = row('SELECT * FROM campaigns WHERE id=?', [(int) $b['id']]) ?? throw new Fail('Campaign not found', 404); need_plan($k['channel']);
    if ($k['status'] !== 'draft') throw new Fail('This campaign is not a draft');
    $r = b_reach($k, $u); $n = $r['count'];
    if ((int) ($b['count'] ?? -1) !== $n) throw new Fail("The audience is now $n people. Check the number and confirm again.", 409);
    if (!$n) throw new Fail('Nobody in this audience can be reached. They need to give permission first.');
    if ($n > $r['left']) throw new Fail("Your plan has {$r['left']} messages left this month. This campaign needs $n.", 402);
    if (setting('paused') === '1') throw new Fail('Sending is paused. Turn it on first.');
    $t = row('SELECT * FROM templates WHERE id=?', [$k['template_id']]) ?? throw new Fail('The template was deleted'); ready($k['channel']); if ($k['channel'] === 'wa') wa_ready_template($t);
    $rep = in_array($b['repeat'] ?? '', ['daily', 'weekly', 'monthly'], true) ? $b['repeat'] : ''; $at = trim($b['send_at'] ?? '');
    q('UPDATE campaigns SET repeat=? WHERE id=?', [$rep, $k['id']]);
    if ($at !== '') {
        $ts = strtotime($at); if (!$ts || $ts < time() - 60) throw new Fail('Choose a time in the future');
        q("UPDATE campaigns SET status='scheduled', send_at=? WHERE id=?", [date('Y-m-d H:i:s', $ts), $k['id']]); note($u['name'], "Scheduled \"{$k['name']}\" for " . date('j M, H:i', $ts));
        return ['status' => 'scheduled', 'send_at' => date('Y-m-d H:i', $ts), 'count' => $n, 'repeat' => $rep];
    }
    return ['status' => 'running', 'count' => start_campaign((int) $k['id'], $u['name'])];
}
function b_stop_campaign(array $b, array $u): array
{
    q("UPDATE queue SET status='skipped', error='Campaign stopped' WHERE campaign_id=? AND status='pending'", [(int) $b['id']]);
    q("UPDATE campaigns SET status='stopped' WHERE id=? AND status IN('running','scheduled','draft')", [(int) $b['id']]); note($u['name'], 'Stopped a campaign'); return ['ok' => true];
}
/* ---------- automations ---------- */
function b_automations(array $b, array $u): array { return ['triggers' => array_map(fn($k, $t) => ['key' => $k, 'label' => $t[0], 'about' => $t[1]], array_keys(TRIGGERS), TRIGGERS), 'rows' => array_map(fn($a) => $a + ['ready' => (int) val('SELECT COUNT(*) FROM contacts WHERE ' . auto_where($a, $a['kind'] ?? 'marketing'))] + message_stats('auto_id=?', [$a['id']]), rows('SELECT a.*, t.name template, t.kind, t.wa_status, t.wa_name FROM automations a LEFT JOIN templates t ON t.id=a.template_id ORDER BY a.id'))]; }
function b_save_automation(array $b, array $u): array
{
    $a = !empty($b['id']) ? row('SELECT * FROM automations WHERE id=?', [(int) $b['id']]) ?? throw new Fail('Automation not found', 404) : ['id' => 0, 'enabled' => 0, 'since' => null, 'name' => '', 'trigger' => '', 'channel' => '', 'template_id' => 0, 'day_from' => 0, 'day_to' => 1, 'cap' => 25]; $was = (int) $a['enabled'];
    $a = array_merge($a, array_intersect_key($b, array_flip(['name', 'trigger', 'channel', 'template_id', 'day_from', 'day_to', 'cap', 'enabled'])));
    if (trim($a['name']) === '') throw new Fail('Give the automation a name'); if (!isset(TRIGGERS[$a['trigger']])) throw new Fail('Choose what starts it');
    $t = row('SELECT * FROM templates WHERE id=? AND channel=?', [(int) $a['template_id'], $a['channel']]) ?? throw new Fail('Choose a template');
    if ((int) $a['day_from'] < 0 || (int) $a['day_to'] < (int) $a['day_from'] || (int) $a['day_to'] > 730 || (int) $a['cap'] < 1 || (int) $a['cap'] > 5000) throw new Fail('Check the days and the daily limit');
    $on = (int) (bool) $a['enabled'];
    if ($on) {
        need_plan($a['channel']); ready($a['channel']); if ($a['channel'] === 'wa') wa_ready_template($t); $max = plan_of(Ws::$row)['automations'];
        if (!$was && (int) val('SELECT COUNT(*) FROM automations WHERE enabled=1 AND id<>?', [$a['id']]) >= $max) throw new Fail("Your plan allows $max active automations", 402);
    }
    $d = ['name' => mb_substr(trim($a['name']), 0, 80), 'trigger' => $a['trigger'], 'channel' => $a['channel'], 'template_id' => (int) $a['template_id'], 'day_from' => (int) $a['day_from'], 'day_to' => (int) $a['day_to'], 'cap' => (int) $a['cap'], 'enabled' => $on, 'since' => $on && !$was ? now() : $a['since']];
    if ($a['id']) q('UPDATE automations SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($d))) . ' WHERE id=?', [...array_values($d), $a['id']]); else insert('automations', $d);
    if ($was && !$on) q("DELETE FROM queue WHERE auto_id=? AND status='pending'", [$a['id']]);
    if ($on !== $was) note($u['name'], "Automation \"{$d['name']}\" turned " . ($on ? 'on' : 'off'));
    return ['ok' => true, 'enabled' => (bool) $on];
}
function b_delete_automation(array $b, array $u): array { q("DELETE FROM queue WHERE auto_id=? AND status='pending'", [(int) $b['id']]); q('DELETE FROM automations WHERE id=?', [(int) $b['id']]); return ['ok' => true]; }
/* ---------- inbox, reviews ---------- */
function b_inbox(array $b, array $u): array { return rows("SELECT c.id,c.name,c.phone,c.wa_out,m.body,m.dir,m.at,(SELECT COUNT(*) FROM messages x WHERE x.contact_id=c.id AND x.dir='in' AND x.seen=0) unread FROM contacts c JOIN messages m ON m.id=(SELECT MAX(id) FROM messages WHERE contact_id=c.id) ORDER BY m.id DESC LIMIT 100"); }
function b_thread(array $b, array $u): array
{
    $c = row('SELECT id,name,phone,city,spent,valid_n,tags,wa_out FROM contacts WHERE id=?', [(int) $b['id']]) ?? throw new Fail('Contact not found', 404); if (!is_demo()) q('UPDATE messages SET seen=1 WHERE contact_id=?', [$c['id']]);
    $last = (string) val("SELECT MAX(at) FROM messages WHERE contact_id=? AND dir='in'", [$c['id']]);
    return $c + ['messages' => array_reverse(rows('SELECT dir,body,who,at FROM messages WHERE contact_id=? ORDER BY id DESC LIMIT 200', [$c['id']])), 'open' => $last > ago(1), 'canReply' => setting('wa_provider', 'meta') === 'meta'];
}
function b_reply(array $b, array $u): array
{
    need_plan('wa'); $c = b_thread($b, $u); $t = trim($b['text'] ?? ''); if ($t === '') throw new Fail('Write a message');
    if (!$c['canReply']) throw new Fail('Reply from the AiSensy live chat'); if (!$c['open']) throw new Fail('WhatsApp allows free replies for 24 hours after the customer writes. Use a template instead.');
    $r = meta_api('POST', setting('meta_phone_id') . '/messages', ['messaging_product' => 'whatsapp', 'to' => $c['phone'], 'type' => 'text', 'text' => ['body' => mb_substr($t, 0, 4000)]]);
    insert('messages', ['contact_id' => $c['id'], 'dir' => 'out', 'body' => $t, 'who' => $u['name'], 'msg_id' => (string) ($r['messages'][0]['id'] ?? ''), 'at' => now(), 'seen' => 1]); return b_thread($b, $u);
}
function b_reviews(array $b, array $u): array { return ['rows' => rows('SELECT * FROM reviews ORDER BY id DESC LIMIT 200'), 'stars' => rows('SELECT stars, COUNT(*) n FROM reviews GROUP BY stars')]; }
function b_save_review(array $b, array $u): array { q('UPDATE reviews SET status=? WHERE id=?', [in_array($b['status'], ['new', 'replied', 'featured'], true) ? $b['status'] : 'new', (int) $b['id']]); return ['ok' => true]; }
/* ---------- settings ---------- */
const WS_KEYS = ['shop', 'shopify_client', 'shopify_secret', 'shopify_token', 'woo_url', 'woo_key', 'woo_secret', 'store_wa_consent', 'wa_provider', 'aisensy_key', 'meta_token', 'meta_phone_id', 'meta_waba_id', 'meta_app_secret', 'smtp_host', 'smtp_port', 'smtp_mode', 'smtp_user', 'smtp_pass', 'from_name', 'from_email', 'mail_footer', 'brand_color', 'mail_day', 'wa_day', 'gap_days', 'hour_from', 'hour_to', 'country_code', 'paused'];
function ws_defaults(): array { return ['wa_provider' => 'meta', 'smtp_port' => '465', 'smtp_mode' => 'ssl', 'brand_color' => '#2b59e8', 'mail_day' => '50', 'wa_day' => '250', 'gap_days' => '7', 'hour_from' => '10', 'hour_to' => '19', 'country_code' => '91', 'paused' => '0', 'store_wa_consent' => '0']; }
function b_settings(array $b, array $u): array
{
    $o = []; $def = ws_defaults(); foreach (WS_KEYS as $k) $o[$k] = in_array($k, SECRETS, true) ? (setting($k) !== '' ? 'saved' : '') : setting($k, $def[$k] ?? '');
    foreach (['mcp_token', 'api_key', 'meta_verify'] as $k) if (setting($k) === '') set_setting($k, bin2hex(random_bytes(20)));
    $hide = is_demo() ? str_repeat('0', 40) : null; $p = plan_of(Ws::$row);
    return $o + ['name' => Ws::$row['name'], 'timezone' => Ws::$row['timezone'], 'currency' => Ws::$row['currency'], 'zones' => DateTimeZone::listIdentifiers(), 'mcp_url' => base_url() . '/mcp/' . Ws::$id . '-' . ($hide ?? setting('mcp_token')), 'api_key' => 'rk_' . Ws::$id . '_' . ($hide ?? setting('api_key')), 'api_url' => base_url() . '/api/v1/contacts',
        'hook_url' => base_url() . '/hook/meta/' . Ws::$id, 'hook_verify' => $hide ?? setting('meta_verify'), 'connected' => connected(), 'sync_error' => setting('sync_error'), 'synced_at' => setting('synced_at') ?: setting('woo_synced_at'), 'can' => ['claude' => (bool) $p['claude'], 'api' => (bool) $p['api']]];
}
function b_save_settings(array $b, array $u): array
{
    foreach (['mail_day' => [1, 20000, 'Daily mail limit'], 'wa_day' => [1, 100000, 'Daily WhatsApp limit'], 'gap_days' => [0, 90, 'Days between messages'], 'hour_from' => [0, 22, 'Start hour'], 'hour_to' => [1, 24, 'End hour']] as $k => [$lo, $hi, $l]) if (isset($b[$k]) && (!is_numeric($b[$k]) || $b[$k] < $lo || $b[$k] > $hi)) throw new Fail("$l must be between $lo and $hi");
    if ((int) ($b['hour_to'] ?? setting('hour_to', '19')) <= (int) ($b['hour_from'] ?? setting('hour_from', '10'))) throw new Fail('The end hour must be after the start hour');
    if (!empty($b['shop']) && !preg_match('/^[a-z0-9-]+\.myshopify\.com$/', $b['shop'])) throw new Fail('The shop address looks like your-shop.myshopify.com');
    if (!empty($b['woo_url']) && !preg_match('#^https://[a-z0-9.-]+(/[\w./-]*)?$#i', $b['woo_url'])) throw new Fail('The WooCommerce address must start with https://');
    if (!empty($b['country_code']) && !preg_match('/^\d{1,4}$/', $b['country_code'])) throw new Fail('The country code is digits only, for example 91');
    foreach (['meta_phone_id', 'meta_waba_id'] as $k) if (!empty($b[$k]) && !ctype_digit($b[$k])) throw new Fail('WhatsApp IDs are digits only');
    if (isset($b['smtp_mode']) && !in_array($b['smtp_mode'], ['ssl', 'tls'], true) && getenv('REACH_ALLOW_LOCAL') !== '1') throw new Fail('Choose SSL or TLS');
    if (isset($b['name'])) {
        if (trim($b['name']) === '') throw new Fail('Add the business name'); if (!in_array($b['timezone'] ?? '', DateTimeZone::listIdentifiers(), true)) throw new Fail('Choose a time zone');
        cq('UPDATE workspaces SET name=?, timezone=?, currency=? WHERE id=?', [mb_substr(trim($b['name']), 0, 80), $b['timezone'], preg_match('/^[A-Z]{3}$/', $b['currency'] ?? '') ? $b['currency'] : 'USD', Ws::$id]); use_ws(Ws::$id);
    }
    foreach (WS_KEYS as $k) if (array_key_exists($k, $b)) { if (in_array($k, SECRETS, true) && ($b[$k] === '' || $b[$k] === 'saved')) continue; set_setting($k, trim((string) $b[$k])); if (in_array($k, ['shopify_client', 'shopify_secret'], true)) set_setting('shopify_until', '0'); }
    note($u['name'], isset($b['paused']) ? ($b['paused'] === '1' ? 'Paused sending' : 'Resumed sending') : 'Changed settings'); return b_settings($b, $u);
}
function b_sync(array $b, array $u): array { set_time_limit(600); $n = sync_store(); set_setting('sync_error', ''); return ['orders' => $n]; }
function b_new_key(array $b, array $u): array { $k = ['claude' => 'mcp_token', 'api' => 'api_key'][$b['which'] ?? ''] ?? throw new Fail('Unknown key'); set_setting($k, bin2hex(random_bytes(20))); note($u['name'], 'Replaced a connection key'); return b_settings($b, $u); }
/* ---------- team, billing, support ---------- */
function b_team(array $b, array $u): array { return crows('SELECT u.id,u.name,u.email,u.seen_at,m.role FROM members m JOIN users u ON u.id=m.user_id WHERE m.workspace_id=? ORDER BY m.role', [Ws::$id]); }
function b_add_member(array $b, array $u): array
{
    if ((int) cval('SELECT COUNT(*) FROM members WHERE workspace_id=?', [Ws::$id]) >= plan_of(Ws::$row)['members']) throw new Fail('Your plan has no free team seats', 402);
    $role = ($b['role'] ?? '') === 'admin' ? 'admin' : 'staff'; $e = strtolower(trim($b['email'] ?? '')); $x = crow('SELECT id FROM users WHERE email=?', [$e]);
    if ($x) { if (cval('SELECT 1 FROM members WHERE workspace_id=? AND user_id=?', [Ws::$id, $x['id']])) throw new Fail('This person is already in your team'); throw new Fail('This email already has an account. Use another email for this team.'); }
    $id = make_user($b['name'] ?? '', $e, $b['password'] ?? ''); cq('INSERT INTO members VALUES(?,?,?)', [Ws::$id, $id, $role]); note($u['name'], 'Added a team member'); return b_team($b, $u);
}
function b_remove_member(array $b, array $u): array
{
    if (cval('SELECT role FROM members WHERE workspace_id=? AND user_id=?', [Ws::$id, (int) $b['id']]) === 'owner') throw new Fail('The owner cannot be removed');
    if (cq('DELETE FROM members WHERE workspace_id=? AND user_id=?', [Ws::$id, (int) $b['id']])->rowCount() && !cval('SELECT 1 FROM members WHERE user_id=?', [(int) $b['id']])) cq('UPDATE users SET active=0 WHERE id=? AND super=0', [(int) $b['id']]);
    return b_team($b, $u);
}
function b_billing(array $b, array $u): array
{
    $p = plan_of(Ws::$row); $lim = fn($x) => $x === PHP_INT_MAX ? -1 : $x;
    return ['plan' => $p['name'], 'plan_id' => (int) $p['id'], 'kind' => Ws::$row['kind'], 'ends_at' => Ws::$row['ends_at'], 'ok' => sub_ok(Ws::$row), 'currency' => conf('currency', 'USD'), 'plans' => crows('SELECT * FROM plans WHERE active=1 ORDER BY sort, month'), 'gateways' => gateways(),
        'use' => [['Contacts', (int) val('SELECT COUNT(*) FROM contacts'), $lim($p['contacts'])], ['Mails this month', month_used('mail'), $lim($p['mail'])], ['WhatsApp this month', month_used('wa'), $lim($p['wa'])], ['Team members', (int) cval('SELECT COUNT(*) FROM members WHERE workspace_id=?', [Ws::$id]), $lim($p['members'])]],
        'payments' => crows('SELECT p.*, l.name plan FROM payments p LEFT JOIN plans l ON l.id=p.plan_id WHERE workspace_id=? ORDER BY p.id DESC LIMIT 50', [Ws::$id]), 'seller' => ['name' => conf('company', app_name()), 'address' => conf('company_address'), 'tax' => conf('company_tax')], 'buyer' => Ws::$row['name']];
}
function b_quote(array $b, array $u): array { return price_for(crow('SELECT * FROM plans WHERE id=? AND active=1', [(int) $b['plan_id']]) ?? throw new Fail('Plan not found'), $b['period'] ?? '', trim($b['coupon'] ?? '')); }
function b_checkout(array $b, array $u): array { return checkout((int) $b['plan_id'], $b['period'] ?? '', trim($b['coupon'] ?? ''), $b['gateway'] ?? '', $u, $b['note'] ?? ''); }
function b_tickets(array $b, array $u): array { return ticket_list('t.workspace_id=' . (int) Ws::$id); }
function b_ticket(array $b, array $u): array { return ticket_get((int) $b['id'], Ws::$id); }
function b_save_ticket(array $b, array $u): array { return ticket_write($b, $u, false); }
function ticket_list(string $w): array { return crows("SELECT t.*, w.name business, u.name person FROM tickets t LEFT JOIN workspaces w ON w.id=t.workspace_id LEFT JOIN users u ON u.id=t.user_id WHERE $w ORDER BY t.status='closed', t.updated_at DESC LIMIT 200"); }
function ticket_get(int $id, ?int $ws): array { $t = crow('SELECT * FROM tickets WHERE id=?', [$id]); if (!$t || ($ws !== null && (int) $t['workspace_id'] !== $ws)) throw new Fail('Ticket not found', 404); return $t + ['messages' => crows('SELECT who,staff,body,at FROM ticket_msgs WHERE ticket_id=? ORDER BY id', [$id])]; }
function ticket_write(array $b, array $u, bool $staff): array
{
    $t = mb_substr(trim($b['body'] ?? ''), 0, 5000); if ($t === '') throw new Fail('Write a message');
    if (!empty($b['id'])) { ticket_get((int) $b['id'], $staff ? null : Ws::$id); $id = (int) $b['id']; cq('UPDATE tickets SET status=?, updated_at=? WHERE id=?', [$staff ? 'answered' : 'open', cnow(), $id]); }
    else { if ($staff || trim($b['subject'] ?? '') === '') throw new Fail('Add a subject'); $id = cinsert('tickets', ['workspace_id' => Ws::$id, 'user_id' => $u['id'], 'subject' => mb_substr(trim($b['subject']), 0, 150), 'at' => cnow(), 'updated_at' => cnow()]); }
    cinsert('ticket_msgs', ['ticket_id' => $id, 'who' => $u['name'], 'staff' => (int) $staff, 'body' => $t, 'at' => cnow()]); return ticket_get($id, null);
}
