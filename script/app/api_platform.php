<?php
/** Super admin API and account functions. */

function make_user(string $n, string $e, string $p, int $super = 0, int $verified = 0): int
{
    $e = strtolower(trim($e)); if (trim($n) === '' || !filter_var($e, FILTER_VALIDATE_EMAIL)) throw new Fail('Add a name and a valid email');
    if (strlen($p) < 8) throw new Fail('Use a password with at least 8 characters'); if (cval('SELECT 1 FROM users WHERE email=?', [$e])) throw new Fail('This email already has an account');
    return cinsert('users', ['name' => mb_substr(trim($n), 0, 80), 'email' => $e, 'pass' => password_hash($p, PASSWORD_DEFAULT), 'super' => $super, 'verified' => $verified, 'at' => cnow()]);
}
/** Creates a business with starter templates, automations (all off) and a signup form. */
function make_business(string $name, int $owner, string $tz = '', string $cur = ''): int
{
    if (trim($name) === '') throw new Fail('Add the business name');
    $plan = (int) (conf('trial_plan') ?: cval('SELECT id FROM plans WHERE active=1 ORDER BY popular DESC, sort LIMIT 1'));
    $id = cinsert('workspaces', ['name' => mb_substr(trim($name), 0, 80), 'owner_id' => $owner, 'plan_id' => $plan, 'kind' => 'trial', 'ends_at' => substr(cnow('+' . (int) conf('trial_days', '14') . ' days'), 0, 10), 'timezone' => in_array($tz, DateTimeZone::listIdentifiers(), true) ? $tz : platform_tz(), 'currency' => preg_match('/^[A-Z]{3}$/', $cur) ? $cur : conf('currency', 'USD'), 'at' => cnow()]);
    cq('INSERT INTO members VALUES(?,?,?)', [$id, $owner, 'owner']); $back = Ws::$id; use_ws($id); starter(); use_ws($back); return $id;
}
function starter(): void
{
    set_setting('country_code', ['Asia/Kolkata' => '91', 'Europe/London' => '44'][Ws::$row['timezone']] ?? (str_starts_with(Ws::$row['timezone'], 'America/') ? '1' : '91'));
    $T = [];
    foreach ([
        ['Welcome', 'mail', 'marketing', 'Welcome, {name}', "Hi {name},\n\nThanks for joining {business}. You will be the first to hear about new products and offers.\n\nReply to this mail any time. A real person reads it.", 'Visit the shop', 'https://example.com', '[]'],
        ['Ask for a review', 'mail', 'marketing', '{name}, how was {product}?', "Hi {name},\n\nYour order should have arrived by now. How did you like {product}?\n\nTwo lines are enough. They help us and other shoppers.", 'Write a review', '{review}', '[]'],
        ['Time to reorder', 'mail', 'marketing', 'Running low on {product}?', "Hi {name},\n\nIt has been {days} days since your last order. If {product} is finishing, now is a good time to restock.", 'Order again', 'https://example.com', '[]'],
        ['We miss you', 'mail', 'marketing', '{name}, it has been a while', "Hi {name},\n\nWe have not seen you for {days} days, and a few new things have arrived since then.", 'See what is new', 'https://example.com', '[]'],
        ['Order returned', 'mail', 'marketing', 'We could not deliver your order', "Hi {name},\n\nOrder {order} came back to us undelivered. We are sorry about that.\n\nReply with a better address or time and we will send it again.", 'Order again', 'https://example.com', '[]'],
        ['Confirm cash order', 'wa', 'utility', '', 'Hi {{1}}, we received your order {{2}} for {{3}}, cash on delivery. Please confirm so we can ship it.', 'Confirm', '', '["{name}","{order}","{amount}"]'],
        ['Welcome', 'wa', 'marketing', '', 'Hi {{1}}, thanks for joining us. You will be the first to hear about new products and offers. Reply STOP to opt out.', 'Visit the shop', 'https://example.com', '["{name}"]'],
        ['Time to reorder', 'wa', 'marketing', '', 'Hi {{1}}, is {{2}} running low? You can order again in a minute. Reply STOP to opt out.', 'Order again', 'https://example.com', '["{name}","{product}"]'],
    ] as $x) $T[$x[1] . $x[0]] = insert('templates', array_combine(['name', 'channel', 'kind', 'subject', 'body', 'button_text', 'button_url', 'wa_params', 'at'], [...$x, now()]));
    foreach ([['Welcome mail', 'welcome', 'mail', 'mailWelcome', 0, 1, 100], ['Confirm cash orders', 'cod', 'wa', 'waConfirm cash order', 0, 1, 200], ['Review request', 'delivered', 'mail', 'mailAsk for a review', 6, 12, 25], ['Reorder reminder', 'delivered', 'mail', 'mailTime to reorder', 20, 44, 25], ['Win back', 'delivered', 'mail', 'mailWe miss you', 45, 365, 25], ['Recover returned orders', 'returned', 'mail', 'mailOrder returned', 2, 30, 15]] as $a)
        insert('automations', ['name' => $a[0], 'trigger' => $a[1], 'channel' => $a[2], 'template_id' => $T[$a[3]], 'day_from' => $a[4], 'day_to' => $a[5], 'cap' => $a[6]]);
    insert('forms', ['title' => 'Get offers first', 'intro' => 'New products and offers on WhatsApp. No spam.', 'button' => 'Join now', 'thanks' => 'You are in. Talk soon!', 'consent' => 'I agree to receive offers from ' . Ws::$row['name'] . ' on WhatsApp and mail. I can opt out any time.', 'color' => '#2b59e8', 'tag' => 'website', 'at' => now()]);
}
function s_overview(array $b, array $u): array
{
    $t = substr(cnow(), 0, 10); $m = substr($t, 0, 7); $cur = conf('currency', 'USD'); $y = substr(cnow('first day of -11 months'), 0, 7);
    // Monthly recurring revenue: each live paid business counted at its latest payment, yearly payments spread over 12 months
    $mrr = "SELECT COALESCE(SUM(CASE p.period WHEN 'year' THEN p.amount/12 ELSE p.amount END),0) FROM payments p JOIN workspaces w ON w.id=p.workspace_id WHERE p.id=(SELECT MAX(id) FROM payments x WHERE x.workspace_id=w.id AND x.status='paid') AND w.kind='paid' AND w.status='active' AND w.ends_at>=? AND p.currency=?";
    return ['currency' => $cur, 'mrr' => (float) cval($mrr, [$t, $cur]), 'month' => $m,
        'revenue' => crows("SELECT substr(paid_at,1,7) m, SUM(amount) amount, COUNT(*) n FROM payments WHERE status='paid' AND currency=? AND substr(paid_at,1,7)>=? GROUP BY m ORDER BY m", [$cur, $y]),
        'signups' => crows('SELECT substr(at,1,7) m, COUNT(*) n FROM workspaces WHERE substr(at,1,7)>=? GROUP BY m ORDER BY m', [$y]), 'messages' => crows('SELECT month m, SUM(mail) mail, SUM(wa) wa FROM usage WHERE month>=? GROUP BY month ORDER BY month', [$y]),
        'count' => crow("SELECT COUNT(*) total, COALESCE(SUM(status='active' AND ends_at>=? AND kind='paid'),0) paid, COALESCE(SUM(status='active' AND ends_at>=? AND kind='trial'),0) trial, COALESCE(SUM(status='active' AND ends_at>=? AND kind='gift'),0) gift, COALESCE(SUM(status='active' AND ends_at<?),0) ended, COALESCE(SUM(status='suspended'),0) suspended, COALESCE(SUM(contacts_n),0) contacts FROM workspaces", [$t, $t, $t, $t]),
        'plans' => crows("SELECT p.name k, COUNT(w.id) n FROM plans p LEFT JOIN workspaces w ON w.plan_id=p.id AND w.status='active' AND w.ends_at>=? AND w.kind<>'trial' GROUP BY p.id ORDER BY p.sort", [$t]), 'gateways' => crows("SELECT gateway k, SUM(amount) amount, COUNT(*) n FROM payments WHERE status='paid' AND currency=? AND amount>0 GROUP BY gateway ORDER BY amount DESC", [$cur]),
        'top' => crows("SELECT w.id, w.name, p.name plan, w.contacts_n, COALESCE(u.mail,0)+COALESCE(u.wa,0) msgs, (SELECT COALESCE(SUM(amount),0) FROM payments x WHERE x.workspace_id=w.id AND x.status='paid' AND x.currency=?) paid FROM workspaces w LEFT JOIN plans p ON p.id=w.plan_id LEFT JOIN usage u ON u.workspace_id=w.id AND u.month=? ORDER BY paid DESC LIMIT 6", [$cur, $m]),
        'ending' => crows("SELECT w.id,w.name,w.ends_at,w.kind,u.email FROM workspaces w LEFT JOIN users u ON u.id=w.owner_id WHERE w.status='active' AND w.ends_at>=? AND w.ends_at<=? ORDER BY w.ends_at LIMIT 8", [$t, substr(cnow('+7 days'), 0, 10)]),
        'waiting' => (int) cval("SELECT COUNT(*) FROM payments WHERE status='pending' AND gateway='manual'"), 'tickets' => (int) cval("SELECT COUNT(*) FROM tickets WHERE status='open'"), 'worker' => is_demo() || (int) conf('worker_at', '0') > time() - 900];
}
function s_businesses(array $b, array $u): array
{
    $t = substr(cnow(), 0, 10); $w = '1=1'; $p = []; $f = $b['filter'] ?? '';
    if (in_array($f, ['paid', 'trial', 'gift'], true)) { $w = "w.status='active' AND w.ends_at>=? AND w.kind=?"; $p = [$t, $f]; } elseif ($f === 'ended') { $w = "w.status='active' AND w.ends_at<?"; $p = [$t]; } elseif ($f === 'suspended') $w = "w.status='suspended'";
    if (($s = trim($b['search'] ?? '')) !== '') { $w .= ' AND (w.name LIKE ? OR u.email LIKE ? OR u.name LIKE ?)'; array_push($p, "%$s%", "%$s%", "%$s%"); } $pg = max(1, (int) ($b['page'] ?? 1));
    return ['total' => (int) cval("SELECT COUNT(*) FROM workspaces w LEFT JOIN users u ON u.id=w.owner_id WHERE $w", $p), 'rows' => crows("SELECT w.*, u.name owner, u.email, p.name plan, COALESCE(g.mail,0) mail, COALESCE(g.wa,0) wa FROM workspaces w LEFT JOIN users u ON u.id=w.owner_id LEFT JOIN plans p ON p.id=w.plan_id LEFT JOIN usage g ON g.workspace_id=w.id AND g.month='" . substr($t, 0, 7) . "' WHERE $w ORDER BY w.id DESC LIMIT 25 OFFSET " . (($pg - 1) * 25), $p)];
}
function s_business(array $b, array $u): array
{
    $w = crow('SELECT w.*, u.name owner, u.email, u.seen_at, u.verified, p.name plan FROM workspaces w LEFT JOIN users u ON u.id=w.owner_id LEFT JOIN plans p ON p.id=w.plan_id WHERE w.id=?', [(int) $b['id']]) ?? throw new Fail('Business not found', 404);
    return $w + ['usage' => crows('SELECT month m, mail, wa FROM usage WHERE workspace_id=? ORDER BY month DESC LIMIT 6', [$w['id']]), 'payments' => crows('SELECT p.*, l.name plan FROM payments p LEFT JOIN plans l ON l.id=p.plan_id WHERE workspace_id=? ORDER BY p.id DESC LIMIT 20', [$w['id']]), 'team' => (int) cval('SELECT COUNT(*) FROM members WHERE workspace_id=?', [$w['id']]), 'log' => crows('SELECT at,who,what FROM audit WHERE workspace_id=? ORDER BY id DESC LIMIT 15', [$w['id']])];
}
function s_save_business(array $b, array $u): array
{
    $w = s_business($b, $u); if (!preg_match('/^\d{4}-\d\d-\d\d$/', $b['ends_at'] ?? '') || !in_array($b['kind'] ?? '', ['trial', 'paid', 'gift'], true) || !cval('SELECT 1 FROM plans WHERE id=?', [(int) $b['plan_id']])) throw new Fail('Check the plan, type and end date');
    $st = ($b['status'] ?? '') === 'suspended' ? 'suspended' : 'active'; cq('UPDATE workspaces SET plan_id=?, kind=?, ends_at=?, status=?, note=? WHERE id=?', [(int) $b['plan_id'], $b['kind'], $b['ends_at'], $st, mb_substr($b['note'] ?? '', 0, 1000), $w['id']]);
    audit($u['name'], "Changed subscription: {$b['kind']}, until {$b['ends_at']}, $st", (int) $w['id']); return s_business($b, $u);
}
function s_add_business(array $b, array $u): array { $id = make_user($b['owner'] ?? '', $b['email'] ?? '', $b['password'] ?? '', 0, 1); try { $w = make_business($b['name'] ?? '', $id); } catch (Throwable $e) { cq('DELETE FROM users WHERE id=?', [$id]); throw $e; } $x = crow('SELECT * FROM users WHERE id=?', [$id]); apply_gift($x); audit($u['name'], 'Created the business', $w); return ['id' => $w]; }
function s_delete_business(array $b, array $u): array
{
    $w = s_business($b, $u); if (trim($b['confirm'] ?? '') !== $w['name']) throw new Fail('Type the business name exactly to delete it'); $id = (int) $w['id'];
    $people = array_column(crows('SELECT user_id FROM members WHERE workspace_id=?', [$id]), 'user_id');
    use_ws($id); $files = array_column(rows('SELECT file FROM media'), 'file'); use_ws(null); Ws::$pool = []; foreach ($files as $f) @unlink(ROOT . '/public/media/' . $f);
    foreach (['', '-wal', '-shm'] as $x) @unlink(STORE . "/workspaces/$id.sqlite$x");
    cq('DELETE FROM members WHERE workspace_id=?', [$id]); cq('DELETE FROM usage WHERE workspace_id=?', [$id]); cq('DELETE FROM workspaces WHERE id=?', [$id]);
    foreach ($people as $p) if (!cval('SELECT 1 FROM members WHERE user_id=? UNION SELECT 1 FROM workspaces WHERE owner_id=?', [$p, $p])) cq('DELETE FROM users WHERE id=? AND super=0', [$p]);
    audit($u['name'], "Deleted the business \"{$w['name']}\"", $id); return ['ok' => true];
}
function s_plans(array $b, array $u): array { return ['currency' => conf('currency', 'USD'), 'rows' => crows('SELECT p.*, (SELECT COUNT(*) FROM workspaces w WHERE w.plan_id=p.id) used FROM plans p ORDER BY sort, month')]; }
function s_save_plan(array $b, array $u): array
{
    if (trim($b['name'] ?? '') === '') throw new Fail('Give the plan a name'); $d = ['name' => mb_substr(trim($b['name']), 0, 40), 'about' => mb_substr(trim($b['about'] ?? ''), 0, 120)];
    foreach (['month', 'year'] as $k) { if (!is_numeric($b[$k] ?? null) || $b[$k] < 0) throw new Fail('Check the prices'); $d[$k] = round((float) $b[$k], 2); }
    foreach (['contacts', 'mail', 'wa', 'members', 'automations', 'sort'] as $k) { if (!is_numeric($b[$k] ?? null) || $b[$k] < -1) throw new Fail('Limits are whole numbers. Use -1 for unlimited.'); $d[$k] = (int) $b[$k]; } foreach (['claude', 'api', 'active', 'popular'] as $k) $d[$k] = (int) !empty($b[$k]);
    if ($d['popular']) cq('UPDATE plans SET popular=0'); if (!empty($b['id'])) cq('UPDATE plans SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($d))) . ' WHERE id=?', [...array_values($d), (int) $b['id']]); else cinsert('plans', $d); audit($u['name'], "Saved plan {$d['name']}"); return ['ok' => true];
}
function s_delete_plan(array $b, array $u): array { if (cval('SELECT 1 FROM workspaces WHERE plan_id=? UNION SELECT 1 FROM payments WHERE plan_id=?', [(int) $b['id'], (int) $b['id']])) throw new Fail('This plan has been used. Turn it off instead.'); cq('DELETE FROM plans WHERE id=?', [(int) $b['id']]); return ['ok' => true]; }
function s_payments(array $b, array $u): array { $f = in_array($b['status'] ?? '', ['paid', 'pending', 'rejected'], true) ? $b['status'] : null; $pg = max(1, (int) ($b['page'] ?? 1)); return ['total' => (int) cval('SELECT COUNT(*) FROM payments' . ($f ? " WHERE status='$f'" : '')), 'rows' => crows("SELECT p.*, w.name business, l.name plan FROM payments p LEFT JOIN workspaces w ON w.id=p.workspace_id LEFT JOIN plans l ON l.id=p.plan_id" . ($f ? " WHERE p.status='$f'" : '') . ' ORDER BY p.id DESC LIMIT 30 OFFSET ' . (($pg - 1) * 30))]; }
function s_decide_payment(array $b, array $u): array
{
    $p = crow("SELECT * FROM payments WHERE id=? AND status='pending'", [(int) $b['id']]) ?? throw new Fail('This payment is not waiting');
    if (!empty($b['approve'])) { settle((int) $p['id']); audit($u['name'], "Approved payment #{$p['id']}", (int) $p['workspace_id']); } else { cq("UPDATE payments SET status='rejected' WHERE id=?", [$p['id']]); audit($u['name'], "Rejected payment #{$p['id']}", (int) $p['workspace_id']); } return ['ok' => true];
}
function s_coupons(array $b, array $u): array { return crows('SELECT * FROM coupons ORDER BY id DESC'); }
function s_save_coupon(array $b, array $u): array
{
    $c = strtoupper(trim($b['code'] ?? '')); if (!preg_match('/^[A-Z0-9_-]{3,20}$/', $c)) throw new Fail('Use 3 to 20 letters or numbers'); $pc = (int) ($b['percent'] ?? 0); if ($pc < 1 || $pc > 100) throw new Fail('The discount is 1 to 100 percent');
    $d = ['code' => $c, 'percent' => $pc, 'max_uses' => max(0, (int) ($b['max_uses'] ?? 0)), 'ends_at' => preg_match('/^\d{4}-\d\d-\d\d$/', $b['ends_at'] ?? '') ? $b['ends_at'] : '', 'active' => (int) !empty($b['active'])]; if (cval('SELECT 1 FROM coupons WHERE code=? AND id<>?', [$c, (int) ($b['id'] ?? 0)])) throw new Fail('This code already exists');
    if (!empty($b['id'])) cq('UPDATE coupons SET code=?,percent=?,max_uses=?,ends_at=?,active=? WHERE id=?', [...array_values($d), (int) $b['id']]); else cinsert('coupons', $d); return ['ok' => true];
}
function s_gifts(array $b, array $u): array { return crows('SELECT g.*, p.name plan, w.name business, w.ends_at FROM gifts g LEFT JOIN plans p ON p.id=g.plan_id LEFT JOIN workspaces w ON w.id=g.workspace_id ORDER BY g.id DESC'); }
function s_give(array $b, array $u): array { $r = give_free($b['email'] ?? '', (int) ($b['plan_id'] ?? 0), (int) ($b['years'] ?? 0)); audit($u['name'], "Gave {$b['years']} years free to {$b['email']}"); return ['result' => $r]; }
function s_remove_gift(array $b, array $u): array { cq("DELETE FROM gifts WHERE id=? AND used_at=''", [(int) $b['id']]); return ['ok' => true]; }
function s_users(array $b, array $u): array { $s = trim($b['search'] ?? ''); return crows('SELECT u.id,u.name,u.email,u.super,u.active,u.verified,u.at,u.seen_at,(SELECT GROUP_CONCAT(w.name, \', \') FROM members m JOIN workspaces w ON w.id=m.workspace_id WHERE m.user_id=u.id) business FROM users u WHERE u.name LIKE ? OR u.email LIKE ? ORDER BY u.id DESC LIMIT 100', ["%$s%", "%$s%"]); }
function s_save_user(array $b, array $u): array { if ((int) $b['id'] === (int) $u['id']) throw new Fail('You cannot change your own account here'); $x = crow('SELECT * FROM users WHERE id=?', [(int) $b['id']]) ?? throw new Fail('User not found'); cq('UPDATE users SET active=?, verified=? WHERE id=?', [(int) !empty($b['active']), (int) !empty($b['verified']), $x['id']]); if (!empty($b['verified']) && !$x['verified']) apply_gift($x); audit($u['name'], "Changed the account {$x['email']}"); return ['ok' => true]; }
function s_tickets(array $b, array $u): array { return ticket_list('1=1'); }
function s_ticket(array $b, array $u): array { return ticket_get((int) $b['id'], null); }
function s_save_ticket(array $b, array $u): array { if (!empty($b['close'])) { cq("UPDATE tickets SET status='closed', updated_at=? WHERE id=?", [cnow(), (int) $b['id']]); return ticket_get((int) $b['id'], null); } return ticket_write($b, $u, true); }
function s_notices(array $b, array $u): array { return crows('SELECT * FROM notices ORDER BY id DESC'); }
function s_save_notice(array $b, array $u): array { if (trim($b['title'] ?? '') === '') throw new Fail('Add a title'); $d = [mb_substr(trim($b['title']), 0, 120), mb_substr(trim($b['body'] ?? ''), 0, 600), (int) !empty($b['active'])]; if (!empty($b['id'])) cq('UPDATE notices SET title=?,body=?,active=? WHERE id=?', [...$d, (int) $b['id']]); else cq('INSERT INTO notices(title,body,active,at) VALUES(?,?,?,?)', [...$d, cnow()]); return ['ok' => true]; }
function s_audit(array $b, array $u): array { return crows('SELECT a.*, w.name business FROM audit a LEFT JOIN workspaces w ON w.id=a.workspace_id ORDER BY a.id DESC LIMIT 200'); }
const PLATFORM_KEYS = ['app_name', 'tagline', 'base_url', 'timezone', 'currency', 'company', 'company_address', 'company_tax', 'support_email', 'register_on', 'landing_on', 'trial_days', 'trial_plan', 'media_mb', 'smtp_host', 'smtp_port', 'smtp_mode', 'smtp_user', 'smtp_pass', 'from_name', 'from_email', 'stripe_on', 'stripe_secret', 'razorpay_on', 'razorpay_key', 'razorpay_secret', 'manual_on', 'manual_text', 'terms', 'privacy', 'connect_key'];
function s_settings(array $b, array $u): array { $d = ['app_name' => 'AuxoraReach', 'currency' => 'USD', 'timezone' => 'UTC', 'register_on' => '1', 'landing_on' => '1', 'trial_days' => '14', 'media_mb' => '500', 'smtp_port' => '465', 'smtp_mode' => 'ssl', 'manual_on' => '1', 'stripe_on' => '0', 'razorpay_on' => '0']; $o = []; foreach (PLATFORM_KEYS as $k) $o[$k] = in_array($k, SECRETS, true) ? (conf($k) !== '' ? 'saved' : '') : conf($k, $d[$k] ?? ''); $w = (int) conf('worker_at', '0'); return $o + ['zones' => DateTimeZone::listIdentifiers(), 'plans' => crows('SELECT id,name FROM plans WHERE active=1 ORDER BY sort'), 'version' => VERSION, 'php' => PHP_VERSION, 'worker_at' => $w ? date('Y-m-d H:i:s', $w) : '', 'cron' => '*/5 * * * * php ' . ROOT . '/cron.php >/dev/null 2>&1', 'size_mb' => round((@filesize(STORE . '/central.sqlite') + array_sum(array_map('filesize', glob(STORE . '/workspaces/*.sqlite') ?: []))) / 1048576, 1)]; }
function s_save_settings(array $b, array $u): array
{
    if (isset($b['timezone']) && !in_array($b['timezone'], DateTimeZone::listIdentifiers(), true)) throw new Fail('Choose a time zone'); if (isset($b['currency']) && !preg_match('/^[A-Z]{3}$/', $b['currency'])) throw new Fail('The currency is three letters, for example USD');
    if (isset($b['base_url']) && !preg_match('#^https?://[^/\s]+$#', $b['base_url'])) throw new Fail('The address looks like https://app.example.com'); if (isset($b['trial_days']) && ((int) $b['trial_days'] < 0 || (int) $b['trial_days'] > 365)) throw new Fail('The trial is 0 to 365 days');
    if (!in_array($k = trim((string) ($b['connect_key'] ?? '')), ['', 'saved', '-'], true) && !preg_match('/^[a-f0-9]{64}$/', $k)) throw new Fail('The Auxora Control key has 64 letters and numbers'); foreach (PLATFORM_KEYS as $k) if (array_key_exists($k, $b)) { if ($k === 'connect_key' && $b[$k] === '-') { set_conf($k, ''); continue; } if (in_array($k, SECRETS, true) && ($b[$k] === '' || $b[$k] === 'saved')) continue; set_conf($k, trim((string) $b[$k])); } audit($u['name'], 'Changed platform settings'); return s_settings($b, $u);
}
function s_test_mail(array $b, array $u): array { smtp_send(smtp_conf(true), $u['email'], ['subject' => app_name() . ' test', 'text' => 'Your platform mail works.', 'html' => '<p>Your platform mail works.</p>']); return ['ok' => true]; }
function s_backup(array $b, array $u): never
{
    $z = new ZipArchive(); $f = tempnam(sys_get_temp_dir(), 'reach'); $z->open($f, ZipArchive::OVERWRITE); $tmp = [];
    foreach (['central.sqlite', ...array_map(fn($x) => 'workspaces/' . basename($x), glob(STORE . '/workspaces/*.sqlite') ?: [])] as $n) { $t = tempnam(sys_get_temp_dir(), 'db'); unlink($t); (new PDO('sqlite:' . STORE . "/$n"))->exec('VACUUM INTO ' . cdb()->quote($t)); $z->addFile($t, $n); $tmp[] = $t; }
    $z->close(); audit($u['name'], 'Downloaded a backup'); header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="backup-' . date('Y-m-d') . '.zip"'); readfile($f); foreach ([$f, ...$tmp] as $t) unlink($t); exit;
}
