<?php
/** Auxora Control connection: the main super admin manages this product through these actions. Off until a key is saved in Settings. */
require_once __DIR__ . '/auxora-connect.php';
const PER_PAGE = 300;

function connect_ws(mixed $id): array { return crow('SELECT * FROM workspaces WHERE id=?', [(int) $id]) ?? throw new ConnectError('Customer not found'); }
function connect_rows(string $sql, array $b, callable $map): array { $r = crows($sql . ' LIMIT ' . (PER_PAGE + 1) . ' OFFSET ' . ((max(1, (int) ($b['page'] ?? 1)) - 1) * PER_PAGE)); $more = count($r) > PER_PAGE; return ['rows' => array_map($map, array_slice($r, 0, PER_PAGE)), 'more' => $more]; }
const CONNECT_CUSTOMER = 'SELECT w.*, u.name owner, u.email, u.seen_at, COALESCE(g.mail,0) mail, COALESCE(g.wa,0) wa, (SELECT COUNT(*) FROM members m WHERE m.workspace_id=w.id) team FROM workspaces w LEFT JOIN users u ON u.id=w.owner_id LEFT JOIN usage g ON g.workspace_id=w.id AND g.month=strftime(\'%Y-%m\',\'now\')';
function connect_customer(array $w): array { return ['id' => (string) $w['id'], 'name' => $w['name'], 'owner' => $w['owner'], 'email' => $w['email'], 'phone' => '', 'plan_id' => (string) $w['plan_id'], 'kind' => $w['kind'] === 'gift' ? 'free' : $w['kind'], 'status' => $w['status'], 'ends_at' => $w['ends_at'], 'created_at' => $w['at'], 'seen_at' => $w['seen_at'], 'usage' => ['Contacts' => (int) $w['contacts_n'], 'WhatsApp this month' => (int) $w['wa'], 'Mails this month' => (int) $w['mail'], 'Team' => (int) $w['team']]]; }
function connect_one(int $id): array { return ['customer' => connect_customer(crow(CONNECT_CUSTOMER . ' WHERE w.id=?', [$id]))]; }
function connect_plan(array $b): int { $p = (int) ($b['plan_id'] ?? 0); if (!cval('SELECT 1 FROM plans WHERE id=?', [$p])) throw new ConnectError('Plan not found'); return $p; }
function connect_by(array $b): string { return 'Auxora Control, ' . mb_substr((string) ($b['by'] ?? ''), 0, 80); }
function connect_guard(callable $f): callable { return function (array $b) use ($f) { try { return $f($b); } catch (Fail $e) { throw new ConnectError($e->getMessage()); } }; }

const PLAN_FIELDS = [['about', 'Short line', 'text'], ['contacts', 'Contacts', 'number'], ['mail', 'Mails a month', 'number'], ['wa', 'WhatsApp a month', 'number'], ['members', 'Team members', 'number'], ['automations', 'Automations', 'number'], ['claude', 'Claude connection', 'switch'], ['api', 'API access', 'switch']];
function connect_serve(): never
{
    if (is_demo()) auxora_connect('', '', []);
    auxora_connect(conf('connect_key'), STORE . '/connect', array_map('connect_guard', [
        'info' => fn($b) => ['product' => app_name(), 'version' => VERSION, 'currency' => conf('currency', 'USD')],
        'customers' => fn($b) => connect_rows(CONNECT_CUSTOMER . ' ORDER BY w.id', $b, 'connect_customer'),
        'plans' => fn($b) => connect_rows('SELECT * FROM plans ORDER BY sort, id', $b, fn($p) => ['id' => (string) $p['id'], 'name' => $p['name'], 'month' => (float) $p['month'], 'year' => (float) $p['year'], 'active' => (bool) $p['active'], 'fields' => array_map(fn($f) => ['key' => $f[0], 'label' => $f[1], 'type' => $f[2], 'value' => $p[$f[0]]], PLAN_FIELDS)]),
        'payments' => fn($b) => connect_rows('SELECT p.*, l.name plan FROM payments p LEFT JOIN plans l ON l.id=p.plan_id ORDER BY p.id', $b, fn($p) => ['id' => (string) $p['id'], 'customer_id' => (string) $p['workspace_id'], 'plan' => $p['plan'], 'period' => $p['period'], 'amount' => (float) $p['amount'], 'currency' => $p['currency'], 'method' => ['stripe' => 'Stripe', 'razorpay' => 'Razorpay', 'manual' => 'Bank transfer', 'free' => 'Free'][$p['gateway']] ?? $p['gateway'], 'status' => $p['status'], 'note' => $p['note'], 'at' => $p['paid_at'] ?: $p['at']]),
        'tickets' => fn($b) => connect_rows('SELECT * FROM tickets ORDER BY id', $b, fn($t) => ['id' => (string) $t['id'], 'customer_id' => (string) $t['workspace_id'], 'subject' => $t['subject'], 'status' => $t['status'], 'updated_at' => $t['updated_at']]),
        'set' => function ($b) {
            $w = connect_ws($b['id'] ?? 0); if (!preg_match('/^\d{4}-\d\d-\d\d$/', $b['ends_at'] ?? '')) throw new ConnectError('Check the end date'); $k = ['trial' => 'trial', 'paid' => 'paid', 'free' => 'gift'][$b['kind'] ?? ''] ?? throw new ConnectError('Check the type'); $s = ($b['status'] ?? '') === 'suspended' ? 'suspended' : 'active';
            cq('UPDATE workspaces SET plan_id=?, kind=?, ends_at=?, status=? WHERE id=?', [connect_plan($b), $k, $b['ends_at'], $s, $w['id']]); audit(connect_by($b), "Changed subscription: $k, until {$b['ends_at']}, $s", (int) $w['id']); return connect_one((int) $w['id']);
        },
        'pay' => function ($b) {
            $w = connect_ws($b['id'] ?? 0); $pl = connect_plan($b); $per = ($b['period'] ?? '') === 'year' ? 'year' : 'month'; if (!is_numeric($b['amount'] ?? null) || $b['amount'] <= 0) throw new ConnectError('Check the amount'); $once = (string) ($b['once'] ?? ''); if (strlen($once) < 8) throw new ConnectError('The payment id is missing');
            cdb()->beginTransaction();
            if (!cq('INSERT OR IGNORE INTO connect_done VALUES(?,?)', [$once, cnow()])->rowCount()) { cdb()->rollBack(); return connect_one((int) $w['id']); }
            cinsert('payments', ['workspace_id' => $w['id'], 'plan_id' => $pl, 'period' => $per, 'amount' => round((float) $b['amount'], 2), 'currency' => conf('currency', 'USD'), 'gateway' => mb_substr((string) ($b['method'] ?? 'manual'), 0, 40), 'status' => 'paid', 'note' => mb_substr((string) ($b['note'] ?? ''), 0, 200), 'at' => cnow(), 'paid_at' => cnow()]);
            $end = add_time((int) $w['id'], $pl, "1 $per", 'paid'); cdb()->commit(); audit(connect_by($b), "Payment recorded, active until $end", (int) $w['id']); return connect_one((int) $w['id']);
        },
        'decide' => fn($b) => s_decide_payment(['id' => $b['id'] ?? 0, 'approve' => !empty($b['approve'])], ['name' => connect_by($b)]),
        'add' => function ($b) {
            $pl = connect_plan($b); if (!preg_match('/^\d{4}-\d\d-\d\d$/', $b['ends_at'] ?? '')) throw new ConnectError('Check the end date'); $k = ['trial' => 'trial', 'paid' => 'paid', 'free' => 'gift'][$b['kind'] ?? ''] ?? 'trial';
            $id = make_user((string) ($b['owner'] ?? ''), (string) ($b['email'] ?? ''), bin2hex(random_bytes(24)), 0, 1); try { $w = make_business((string) ($b['name'] ?? ''), $id); } catch (Throwable $e) { cq('DELETE FROM users WHERE id=?', [$id]); throw $e; }
            cq('UPDATE workspaces SET plan_id=?, kind=?, ends_at=? WHERE id=?', [$pl, $k, $b['ends_at'], $w]); $t = bin2hex(random_bytes(20)); cq('UPDATE users SET token=?, token_until=? WHERE id=?', [hash('sha256', "reset:$t"), time() + 7 * 86400, $id]);
            audit(connect_by($b), 'Created the business', $w); return connect_one($w) + ['link' => base_url() . "/#reset-$id-$t"]; // the owner chooses the password; nobody else sees it
        },
        'save_plan' => function ($b) {
            $f = (array) ($b['fields'] ?? []); $id = (int) ($b['id'] ?? 0); $old = $id ? (crow('SELECT * FROM plans WHERE id=?', [$id]) ?? throw new ConnectError('Plan not found')) : ['popular' => 0, 'sort' => 9, 'contacts' => 1000, 'mail' => 1000, 'wa' => 1000, 'members' => 1, 'automations' => 3, 'claude' => 1, 'api' => 0, 'about' => ''];
            return s_save_plan(array_intersect_key($f, array_flip(array_column(PLAN_FIELDS, 0))) + ['id' => $id, 'name' => $b['name'] ?? '', 'month' => $b['month'] ?? '', 'year' => $b['year'] ?? '', 'active' => !empty($b['active'])] + $old, ['name' => connect_by($b)]);
        },
        'ticket' => fn($b) => ['messages' => ticket_get((int) ($b['id'] ?? 0), null)['messages']],
        'reply' => function ($b) { $u = crow('SELECT * FROM users WHERE super=1 ORDER BY id LIMIT 1'); $u['name'] = mb_substr((string) ($b['by'] ?? 'Support'), 0, 80); $t = trim((string) ($b['body'] ?? '')); if ($t !== '') ticket_write(['id' => (int) $b['id'], 'body' => $t], $u, true); if (!empty($b['close'])) s_save_ticket(['id' => (int) $b['id'], 'close' => 1], $u); return []; },
        'open' => function ($b) { $w = ($b['id'] ?? '') === '' ? 0 : (int) connect_ws($b['id'])['id']; $t = bin2hex(random_bytes(24)); cq('DELETE FROM sso WHERE until<?', [time()]); cinsert('sso', ['token' => hash('sha256', $t), 'workspace_id' => $w, 'who' => connect_by($b), 'until' => time() + 60]); return ['url' => base_url() . "/auxora-in/$t"]; },
    ]));
}
/** Uses a one-time link and returns what the session should hold. */
function connect_enter(string $t): ?array
{
    $h = hash('sha256', $t); $s = crow('SELECT * FROM sso WHERE token=? AND until>=?', [$h, time()]); if (!$s || cq('DELETE FROM sso WHERE token=?', [$h])->rowCount() !== 1) return null;
    $id = (int) cval('SELECT id FROM users WHERE super=1 AND active=1 ORDER BY id LIMIT 1'); if (!$id) return null; audit($s['who'], $s['workspace_id'] ? 'Opened the business panel' : 'Opened super admin', $s['workspace_id'] ?: null);
    return ['uid' => $id] + ($s['workspace_id'] ? ['as' => (int) $s['workspace_id']] : []);
}
