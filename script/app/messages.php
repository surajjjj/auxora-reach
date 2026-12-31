<?php
/** Messages: build, send, queue, automations, inbox and the background worker. */

function first_name(?string $n): string { $n = trim(preg_replace('/[^\p{L}\p{M}\s.\'-]/u', '', (string) $n)); $n = explode(' ', $n)[0]; return mb_strlen($n) < 2 ? 'there' : mb_convert_case($n, MB_CASE_TITLE); }
const FIELDS = ['{name}', '{product}', '{order}', '{amount}', '{city}', '{days}', '{business}'];
function fill(string $s, array $c, ?array $o = null): string
{
    $at = ($c['last_at'] ?? '') ?: ($c['at'] ?? '');
    return strtr($s, ['{name}' => first_name($c['name'] ?? ''), '{product}' => ($o['product'] ?? $c['last_product'] ?? '') ?: 'your order', '{order}' => $o['name'] ?? $c['last_order'] ?? '', '{city}' => ($c['city'] ?? '') ?: 'your city', '{business}' => Ws::$row['name'] ?? '',
        '{amount}' => number_format((float) ($o['amount'] ?? $c['last_amount'] ?? 0)), '{days}' => (string) max(0, (int) floor((time() - strtotime($at ?: 'now')) / 86400)), '{review}' => link_for('r', (int) ($c['id'] ?? 0))]);
}
/** Signed public link: u = unsubscribe, r = review, c = tracked click */
function link_for(string $what, int $id): string { $w = Ws::$id; return base_url() . "/$what/$w-$id-" . sign("$what:$w:$id"); }
function media(mixed $id): ?array { $m = $id ? row('SELECT * FROM media WHERE id=?', [(int) $id]) : null; if ($m) $m['url'] = base_url() . '/media/' . $m['file']; return $m; }

function mail_parts(array $t, array $c, ?array $o = null, int $qid = 0): array
{
    $body = fill($t['body'], $c, $o); $url = fill($t['button_url'] ?? '', $c, $o); $m = media($t['media_id'] ?? null); $out = link_for('u', (int) ($c['id'] ?? 0));
    $go = $qid && preg_match('#^https?://#', $url) ? link_for('c', $qid) : $url; $brand = preg_match('/^#[0-9a-f]{6}$/i', setting('brand_color')) ? setting('brand_color') : '#2b59e8'; $foot = trim(setting('mail_footer') ?: Ws::$row['name']);
    $html = '<!doctype html><html><body style="margin:0;background:#f1f3f7;font:16px/1.6 Arial,sans-serif;color:#1b2130"><div style="max-width:560px;margin:0 auto;padding:20px 12px"><div style="background:#fff;border-radius:10px;overflow:hidden"><div style="background:' . $brand . ';color:#fff;padding:16px 24px;font-size:19px;font-weight:bold">' . h(Ws::$row['name']) . '</div>';
    if ($m && str_starts_with($m['mime'], 'image/')) $html .= '<img src="' . h($m['url']) . '" alt="" width="560" style="display:block;width:100%;height:auto">';
    $html .= '<div style="padding:24px">';
    foreach (preg_split('/\n\s*\n/', $body) as $p) $html .= '<p style="margin:0 0 16px">' . nl2br(h($p)) . '</p>';
    if ($m && str_starts_with($m['mime'], 'video/')) $html .= '<p style="margin:0 0 16px"><a href="' . h($m['url']) . '" style="color:' . $brand . ';font-weight:bold">&#9654; Watch the video</a></p>';
    if (($t['button_text'] ?? '') !== '' && preg_match('#^https?://#', $url)) $html .= '<p style="margin:8px 0 4px"><a href="' . h($go) . '" style="display:inline-block;background:' . $brand . ';color:#fff;text-decoration:none;padding:12px 22px;border-radius:7px;font-weight:bold">' . h($t['button_text']) . '</a></p>';
    $html .= '</div></div><p style="font-size:12px;color:#5d667a;text-align:center;margin:16px 8px">' . h($foot) . '<br><a href="' . h($out) . '" style="color:#5d667a">Unsubscribe</a></p></div></body></html>';
    return ['subject' => fill($t['subject'] ?? '', $c, $o), 'html' => $html, 'text' => $body . ($url ? "\n\n" . ($t['button_text'] ?? '') . ": $url" : '') . ($m ? "\n\n{$m['url']}" : '') . "\n\n$foot\nUnsubscribe: $out", 'unsub' => $out];
}
function smtp_conf(bool $platform): array
{
    $g = $platform ? 'conf' : 'setting'; $a = [];
    foreach (['host', 'port', 'mode', 'user', 'pass'] as $k) $a[$k] = $g("smtp_$k");
    $a['from'] = $g('from_email') ?: $a['user']; $a['name'] = $g('from_name') ?: ($platform ? app_name() : Ws::$row['name']); $a['trusted'] = $platform;
    return $a;
}
function smtp_send(array $a, string $to, array $m): void
{
    if ($a['host'] === '' || $a['from'] === '') throw new Fail('The mail account is not connected yet');
    foreach ([$to, $a['from']] as $x) if (!filter_var($x, FILTER_VALIDATE_EMAIL)) throw new Fail("Invalid email address: $x");
    if (!in_array((int) $a['port'], [25, 465, 587, 2525], true) && getenv('REACH_ALLOW_LOCAL') !== '1') throw new Fail('Use mail port 465, 587, 2525 or 25');
    $ip = $a['trusted'] ? $a['host'] : public_ip($a['host']);
    $ctx = stream_context_create(['ssl' => ['peer_name' => $a['host'], 'SNI_enabled' => true]]);
    $s = @stream_socket_client(($a['mode'] === 'ssl' ? 'ssl://' : 'tcp://') . $ip . ':' . (int) $a['port'], $no, $err, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$s) throw new Fail("Could not connect to the mail server: $err", 502);
    stream_set_timeout($s, 30);
    $cmd = function (?string $line, array $ok) use ($s): void {
        if ($line !== null) fwrite($s, "$line\r\n");
        $r = '';
        do { $l = fgets($s, 1024); if ($l === false) throw new Fail('The mail server did not answer', 502); $r .= $l; } while (($l[3] ?? '') === '-');
        if (!in_array((int) $r, $ok, true)) throw new Fail('Mail server: ' . mb_substr(trim($r), 0, 180), 502);
    };
    try {
        $me = parse_url(base_url(), PHP_URL_HOST) ?: 'localhost';
        $cmd(null, [220]); $cmd("EHLO $me", [250]);
        if ($a['mode'] === 'tls') { $cmd('STARTTLS', [220]); if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new Fail('The mail server refused a secure connection', 502); $cmd("EHLO $me", [250]); }
        if ($a['pass'] !== '') { $cmd('AUTH LOGIN', [334]); $cmd(base64_encode($a['user']), [334]); $cmd(base64_encode($a['pass']), [235]); }
        $cmd("MAIL FROM:<{$a['from']}>", [250]); $cmd("RCPT TO:<$to>", [250, 251]); $cmd('DATA', [354]);
        $b = bin2hex(random_bytes(12)); $enc = fn($x) => '=?UTF-8?B?' . base64_encode(str_replace(["\r", "\n"], ' ', $x)) . '?=';
        $msg = ['Date: ' . date('r'), 'From: ' . $enc($a['name']) . " <{$a['from']}>", "To: <$to>", 'Subject: ' . $enc($m['subject']), 'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . explode('@', $a['from'])[1] . '>', 'MIME-Version: 1.0'];
        if (!empty($m['unsub'])) array_push($msg, "List-Unsubscribe: <{$m['unsub']}>", 'List-Unsubscribe-Post: List-Unsubscribe=One-Click');
        array_push($msg, "Content-Type: multipart/alternative; boundary=\"$b\"", '');
        foreach (['plain' => $m['text'], 'html' => $m['html']] as $k => $v) array_push($msg, "--$b", "Content-Type: text/$k; charset=UTF-8", 'Content-Transfer-Encoding: base64', '', rtrim(chunk_split(base64_encode($v))), '');
        $cmd(implode("\r\n", $msg) . "\r\n--$b--\r\n.", [250]);
        fwrite($s, "QUIT\r\n");
    } finally { fclose($s); }
}
/** Account mail from the platform itself: password reset, verification, receipts. */
function system_mail(string $to, string $subject, string $text, string $button = '', string $url = ''): bool
{
    if (conf('smtp_host') === '' || is_demo()) return false;
    $html = '<div style="font:16px/1.6 Arial,sans-serif;color:#1b2130;max-width:520px;margin:24px auto;padding:0 16px"><h2 style="color:#2b59e8">' . h(app_name()) . '</h2><p>' . nl2br(h($text)) . '</p>' . ($url ? '<p><a href="' . h($url) . '" style="display:inline-block;background:#2b59e8;color:#fff;text-decoration:none;padding:12px 22px;border-radius:7px;font-weight:bold">' . h($button) . '</a></p>' : '') . '</div>';
    try { smtp_send(smtp_conf(true), $to, ['subject' => $subject, 'text' => $text . ($url ? "\n\n$url" : ''), 'html' => $html]); return true; }
    catch (Throwable $e) { error_log('System mail: ' . $e->getMessage()); return false; }
}

/* ---------- WhatsApp ---------- */
function meta_api(string $method, string $path, ?array $body = null): array
{
    if (setting('meta_token') === '') throw new Fail('The WhatsApp Cloud API token is missing');
    [$c, , $j] = http($method, (getenv('REACH_META') ?: 'https://graph.facebook.com') . '/' . setting('meta_version', 'v23.0') . "/$path", ['Content-Type: application/json', 'Authorization: Bearer ' . setting('meta_token')], $body ? json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null);
    if ($c < 200 || $c > 299 || isset($j['error'])) throw new Fail('WhatsApp: ' . mb_substr($j['error']['error_user_msg'] ?? $j['error']['message'] ?? "code $c", 0, 220), 502);
    return (array) $j;
}
/** @return string provider message id, used later for delivered and read ticks */
function wa_send(array $t, array $c, ?array $o = null): string
{
    if ($t['wa_name'] === '') throw new Fail('This WhatsApp template has no approved name yet');
    $params = array_map(fn($p) => trim(preg_replace('/\s+/', ' ', fill((string) $p, $c, $o))) ?: '-', json_decode($t['wa_params'], true) ?: []); $m = media($t['media_id']);
    if (setting('wa_provider', 'meta') === 'aisensy') {
        $d = ['apiKey' => setting('aisensy_key'), 'campaignName' => $t['wa_name'], 'destination' => $c['phone'], 'userName' => first_name($c['name']), 'source' => app_name(), 'templateParams' => $params];
        if ($m) $d['media'] = ['url' => $m['url'], 'filename' => $m['orig']];
        [$code, $raw, $j] = http('POST', getenv('REACH_AISENSY') ?: 'https://backend.aisensy.com/campaign/t1/api/v2', ['Content-Type: application/json'], json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($code < 200 || $code > 299 || !empty($j['errorMessage']) || in_array($j['success'] ?? true, [false, 'false'], true)) throw new Fail('AiSensy: ' . mb_substr($j['errorMessage'] ?? $j['message'] ?? $raw, 0, 200), 502);
        return (string) ($j['submitted_message_id'] ?? '');
    }
    $parts = [];
    if ($m) { $k = str_starts_with($m['mime'], 'video/') ? 'video' : 'image'; $parts[] = ['type' => 'header', 'parameters' => [['type' => $k, $k => ['link' => $m['url']]]]]; }
    if ($params) $parts[] = ['type' => 'body', 'parameters' => array_map(fn($p) => ['type' => 'text', 'text' => $p], $params)];
    $r = meta_api('POST', setting('meta_phone_id') . '/messages', ['messaging_product' => 'whatsapp', 'to' => $c['phone'], 'type' => 'template', 'template' => ['name' => $t['wa_name'], 'language' => ['code' => $t['wa_lang'] ?: 'en']] + ($parts ? ['components' => $parts] : [])]);
    return (string) ($r['messages'][0]['id'] ?? '');
}
function wa_ready_template(array $t): void
{
    if ($t['wa_name'] === '') throw new Fail('Add the approved WhatsApp template name first');
    if (setting('wa_provider', 'meta') === 'meta' && $t['wa_status'] !== 'APPROVED') throw new Fail('WhatsApp has not approved this template yet. Submit it, then press Sync.');
}
function ready(string $ch): void
{
    if ($ch === 'mail' && (setting('smtp_host') === '' || (setting('from_email') ?: setting('smtp_user')) === '')) throw new Fail('Connect your mail account in Integrations first');
    if ($ch === 'wa' && !(setting('wa_provider', 'meta') === 'aisensy' ? setting('aisensy_key') : (setting('meta_token') && setting('meta_phone_id')))) throw new Fail('Connect WhatsApp in Integrations first');
}
function send_to(string $ch, array $t, array $c, ?array $o = null, int $qid = 0): string
{
    if (is_demo()) return 'demo';
    if ($ch === 'mail') { smtp_send(smtp_conf(false), $c['email'], mail_parts($t, $c, $o, $qid)); return ''; }
    return wa_send($t, $c, $o);
}

/* ---------- campaigns and automations ---------- */
function start_campaign(int $id, string $who): int
{
    $k = row('SELECT * FROM campaigns WHERE id=?', [$id]) ?? throw new Fail('Campaign not found', 404);
    if (!in_array($k['status'], ['draft', 'scheduled'], true)) throw new Fail('This campaign has already started');
    $t = row('SELECT * FROM templates WHERE id=?', [$k['template_id']]) ?? throw new Fail('The template was deleted');
    ready($k['channel']); if ($k['channel'] === 'wa') wa_ready_template($t);
    q('INSERT OR IGNORE INTO queue(campaign_id,contact_id,channel,template_id,at) SELECT ?,id,?,?,? FROM contacts WHERE (' . seg_where($k['segment']) . ') AND ' . reach_where($k['channel'], $t['kind']) . ' ORDER BY last_at DESC, id', [$id, $k['channel'], $t['id'], now()]);
    $n = (int) val('SELECT COUNT(*) FROM queue WHERE campaign_id=?', [$id]);
    q('UPDATE campaigns SET status=?, total=? WHERE id=?', [$n ? 'running' : 'done', $n, $id]);
    if ($k['repeat'] !== '') {
        $next = strtotime('+1 ' . ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month'][$k['repeat']], strtotime($k['send_at'] ?: now()));
        while ($next <= time()) $next = strtotime('+1 ' . ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month'][$k['repeat']], $next);
        insert('campaigns', ['status' => 'scheduled', 'send_at' => date('Y-m-d H:i:s', $next), 'at' => now(), 'total' => $n] + array_intersect_key($k, array_flip(['name', 'channel', 'template_id', 'segment', 'repeat', 'by_whom'])));
    }
    note($who, "Campaign \"{$k['name']}\" started for $n contacts");
    return $n;
}
/** trigger => [label, what it means, uses orders, SQL] */
const TRIGGERS = [
    'welcome' => ['New contact', 'Someone joins through a form, the API or an import', "1=1"],
    'cod' => ['Cash order placed', 'A new cash-on-delivery order arrives', "last_state='open' AND last_pay='COD'"],
    'delivered' => ['Order delivered', 'Days since a delivered order', "last_state='delivered'"],
    'vip' => ['VIP order delivered', 'Same, only for buyers with 3 or more orders', "last_state='delivered' AND valid_n>=3"],
    'returned' => ['Delivery returned', 'The parcel came back undelivered', "last_state='returned'"],
    'cancelled' => ['Order cancelled', 'Days since a cancelled order', "last_state='cancelled'"],
];
function auto_where(array $a, string $kind): string
{
    $lead = $a['trigger'] === 'welcome'; $col = $lead ? 'contacts.at' : 'last_at'; $key = $lead ? "'join'" : 'contacts.last_order'; $id = (int) $a['id'];
    $x = TRIGGERS[$a['trigger']][2] . " AND $col<='" . ago((int) $a['day_from']) . "' AND $col>'" . ago((int) $a['day_to'] + 1) . "' AND " . reach_where($a['channel'], $kind) . " AND NOT EXISTS(SELECT 1 FROM queue u WHERE u.auto_id=$id AND u.contact_id=contacts.id AND u.order_name=$key)";
    // These two react to an event, so they never look further back than the moment they were switched on.
    if ($lead || $a['trigger'] === 'cod') return "$x AND $col>='" . ($a['since'] ?: now()) . "'";
    return "$x AND NOT EXISTS(SELECT 1 FROM queue u WHERE u.contact_id=contacts.id AND (u.status IN('pending','sending') OR u.sent_at>'" . ago((int) setting('gap_days', '7')) . "'))";
}
function sent_today(string $ch): int { return (int) val('SELECT COUNT(*) FROM queue WHERE channel=? AND sent_at>=?', [$ch, date('Y-m-d')]); }
function month_used(string $ch, ?int $ws = null): int { return (int) cval("SELECT $ch FROM usage WHERE workspace_id=? AND month=?", [$ws ?? Ws::$id, substr(cnow(), 0, 7)]); }
function count_use(string $ch): void { cq("INSERT INTO usage(workspace_id,month,$ch) VALUES(?,?,1) ON CONFLICT(workspace_id,month) DO UPDATE SET $ch=$ch+1", [Ws::$id, substr(cnow(), 0, 7)]); }

/** One pass for the selected business. */
function work(): array
{
    $r = ['synced' => 0, 'queued' => 0, 'sent' => 0, 'failed' => 0];
    if (setting('shop') . setting('woo_url') !== '' && time() - (int) setting('sync_try', '0') > 900 && !is_demo()) {
        set_setting('sync_try', (string) time());
        try { $r['synced'] = sync_store(); set_setting('sync_error', ''); }
        catch (Throwable $e) { if (db()->inTransaction()) db()->rollBack(); set_setting('sync_error', $e instanceof Fail ? $e->getMessage() : 'Sync failed'); if (!$e instanceof Fail) error_log((string) $e); }
    }
    if (setting('paused') === '1' || is_demo()) return $r;
    foreach (rows("SELECT id,name FROM campaigns WHERE status='scheduled' AND send_at<=?", [now()]) as $k)
        try { start_campaign((int) $k['id'], 'Schedule'); } catch (Fail $e) { q("UPDATE campaigns SET status='draft' WHERE id=?", [$k['id']]); note('Schedule', "\"{$k['name']}\" did not start: " . $e->getMessage()); }
    foreach (rows('SELECT a.*, t.kind FROM automations a JOIN templates t ON t.id=a.template_id WHERE a.enabled=1 ORDER BY a.id') as $a) {
        $left = (int) $a['cap'] - (int) val('SELECT COUNT(*) FROM queue WHERE auto_id=? AND at>=?', [$a['id'], date('Y-m-d')]);
        if ($left > 0) $r['queued'] += q('INSERT OR IGNORE INTO queue(auto_id,contact_id,channel,template_id,order_name,at) SELECT ?,id,?,?,' . ($a['trigger'] === 'welcome' ? "'join'" : 'last_order') . ',? FROM contacts WHERE ' . auto_where($a, $a['kind']) . " ORDER BY COALESCE(last_at,at) DESC LIMIT $left", [$a['id'], $a['channel'], $a['template_id'], now()])->rowCount();
    }
    $h = (int) date('G'); $from = (int) setting('hour_from', '10'); $to = (int) setting('hour_to', '19'); $open = $h >= $from && $h < $to; $runs = max(1, ($to - $from) * 12); $plan = plan_of(Ws::$row);
    foreach (['mail', 'wa'] as $ch) {
        $day = (int) setting("{$ch}_day", $ch === 'mail' ? '50' : '250');
        $left = min($day - sent_today($ch), $plan[$ch] - month_used($ch));
        if ($left <= 0) continue;
        $take = min($left, max(1, (int) ceil($day * 2 / $runs))); // the day's quota goes out over the first half of the sending window
        $bad = 0;
        foreach (rows("SELECT q.*, t.kind FROM queue q JOIN templates t ON t.id=q.template_id LEFT JOIN campaigns k ON k.id=q.campaign_id WHERE q.status='pending' AND q.channel=? AND (k.id IS NULL OR k.status='running')" . ($open ? '' : " AND t.kind='utility' AND $h BETWEEN 8 AND 21") . " ORDER BY t.kind='utility' DESC, q.campaign_id IS NULL, q.id LIMIT $take", [$ch]) as $x) {
            $c = row('SELECT * FROM contacts WHERE id=? AND ' . reach_where($ch, $x['kind']), [$x['contact_id']]); $t = row('SELECT * FROM templates WHERE id=?', [$x['template_id']]);
            $order = $x['order_name'] !== '' && $x['order_name'] !== 'join' ? $x['order_name'] : null; $o = $order ? row('SELECT * FROM orders WHERE name=?', [$order]) : null;
            if (!$c || !$t || ($order && $c['last_order'] !== $order)) { q("UPDATE queue SET status='skipped', error='Opted out or ordered again' WHERE id=?", [$x['id']]); continue; }
            // Marked before sending: if the server stops midway, nobody gets the message twice.
            q("UPDATE queue SET status='sending', sent_at=? WHERE id=?", [now(), $x['id']]);
            try { $mid = send_to($ch, $t, $c, $o, (int) $x['id']); q("UPDATE queue SET status='sent', msg_id=? WHERE id=?", [$mid, $x['id']]); count_use($ch); $r['sent']++; $bad = 0; }
            catch (Throwable $e) {
                if (!$e instanceof Fail) error_log((string) $e);
                q("UPDATE queue SET status='failed', error=?, sent_at=NULL WHERE id=?", [$e instanceof Fail ? mb_substr($e->getMessage(), 0, 250) : 'Server error', $x['id']]); $r['failed']++;
                if (++$bad >= 5) { set_setting('paused', '1'); note('System', 'Sending paused after 5 failures in a row: ' . $e->getMessage()); break 2; }
            }
        }
    }
    db()->exec("UPDATE campaigns SET status='done' WHERE status='running' AND NOT EXISTS(SELECT 1 FROM queue WHERE campaign_id=campaigns.id AND status IN('pending','sending'))");
    return $r;
}
/** All businesses. Called by cron every 5 minutes. */
function work_all(): array
{
    $lock = fopen(STORE . '/worker.lock', 'c');
    if (!flock($lock, LOCK_EX | LOCK_NB)) return ['busy' => true];
    set_conf('worker_at', (string) time()); $end = time() + 270; $out = [];
    try { check_pending_payments(); } catch (Throwable $e) { error_log((string) $e); }
    // Start where the last pass stopped, so a long list of businesses is served fairly.
    $last = (int) conf('worker_last', '0');
    foreach (crows("SELECT id FROM workspaces WHERE status='active' ORDER BY id<=?, id", [$last]) as $w) {
        if (time() > $end) break;
        try { use_ws((int) $w['id']); if (sub_ok(Ws::$row)) $out[$w['id']] = work(); } catch (Throwable $e) { error_log((string) $e); }
        set_conf('worker_last', (string) $w['id']);
    }
    use_ws(null);
    return $out;
}
/** Orders within 7 days of a message, counted once, for the latest message before the order. */
function results(string $where, array $p = [], string $since = ''): array
{
    return row("SELECT COUNT(*) orders, COALESCE(SUM(o.amount),0) amount FROM orders o WHERE o.state NOT IN('returned','cancelled','refund')" . ($since ? ' AND o.at>=' . db()->quote($since) : '') . " AND
      (SELECT q.id FROM queue q WHERE q.contact_id=o.contact_id AND q.status='sent' AND q.sent_at<o.at AND q.sent_at>=datetime(o.at,'-7 days') ORDER BY q.sent_at DESC, q.id DESC LIMIT 1) IN (SELECT id FROM queue WHERE $where)", $p);
}
/** Incoming WhatsApp events: delivered and read ticks, replies, STOP. */
function meta_webhook(array $body): void
{
    foreach ($body['entry'] ?? [] as $e) foreach ($e['changes'] ?? [] as $ch) {
        $v = $ch['value'] ?? [];
        if (isset($v['metadata']['phone_number_id']) && $v['metadata']['phone_number_id'] !== setting('meta_phone_id')) continue;
        foreach ($v['statuses'] ?? [] as $s) {
            $at = date('Y-m-d H:i:s', (int) ($s['timestamp'] ?? time())); $id = (string) ($s['id'] ?? '');
            if ($id === '') continue;
            match ($s['status'] ?? '') {
                'delivered' => q('UPDATE queue SET delivered_at=COALESCE(delivered_at,?) WHERE msg_id=?', [$at, $id]),
                'read' => q('UPDATE queue SET read_at=COALESCE(read_at,?), delivered_at=COALESCE(delivered_at,?) WHERE msg_id=?', [$at, $at, $id]),
                'failed' => q("UPDATE queue SET status='failed', error=? WHERE msg_id=?", ['WhatsApp: ' . mb_substr($s['errors'][0]['title'] ?? 'not delivered', 0, 200), $id]),
                default => null,
            };
        }
        foreach ($v['messages'] ?? [] as $m) {
            if (val('SELECT 1 FROM messages WHERE msg_id=?', [$m['id'] ?? ''])) continue;
            $text = $m['text']['body'] ?? $m['button']['text'] ?? $m['interactive']['button_reply']['title'] ?? '[' . ($m['type'] ?? 'message') . ']';
            try { $c = save_contact(['phone' => '+' . ($m['from'] ?? ''), 'name' => $v['contacts'][0]['profile']['name'] ?? '', 'source' => 'whatsapp']); } catch (Fail) { continue; }
            if (!$c['id']) continue;
            insert('messages', ['contact_id' => $c['id'], 'dir' => 'in', 'body' => mb_substr($text, 0, 4000), 'msg_id' => (string) $m['id'], 'at' => date('Y-m-d H:i:s', (int) ($m['timestamp'] ?? time()))]);
            if (preg_match('/^\s*(stop|unsubscribe|cancel messages|band karo)\s*[.!]?\s*$/i', $text)) q('UPDATE contacts SET wa_out=1 WHERE id=?', [$c['id']]);
        }
    }
}
