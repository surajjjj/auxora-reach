<?php
/** Plans, subscriptions, payments, free access. */

function plan_of(array $w): array
{
    static $cache = [];
    $id = (int) ($w['plan_id'] ?? 0);
    $p = $cache[$id] ??= crow('SELECT * FROM plans WHERE id=?', [$id]) ?? ['id' => 0, 'name' => 'No plan', 'contacts' => 0, 'mail' => 0, 'wa' => 0, 'members' => 1, 'automations' => 0, 'claude' => 0, 'api' => 0, 'month' => 0, 'year' => 0];
    foreach (['contacts', 'mail', 'wa', 'members', 'automations'] as $k) $p[$k] = (int) $p[$k] < 0 ? PHP_INT_MAX : (int) $p[$k]; // -1 = unlimited
    return $p;
}
function sub_ok(array $w): bool { return $w['status'] === 'active' && (string) $w['ends_at'] >= substr(cnow(), 0, 10); }
function need_plan(string $feature): void
{
    if (!sub_ok(Ws::$row)) throw new Fail('Your subscription has ended. Choose a plan in Billing to continue.', 402);
    if (!plan_of(Ws::$row)[$feature]) throw new Fail('This feature is not in your plan. You can upgrade in Billing.', 402);
}
function add_time(int $ws, int $plan, string $period, string $kind): string
{
    $w = crow('SELECT * FROM workspaces WHERE id=?', [$ws]); $today = substr(cnow(), 0, 10);
    // Renewing the same plan adds to the remaining days; changing plan starts today.
    $from = $w['ends_at'] > $today && (int) $w['plan_id'] === $plan && $w['kind'] !== 'trial' ? $w['ends_at'] : $today;
    $end = date('Y-m-d', strtotime($from . ' +' . $period));
    cq('UPDATE workspaces SET plan_id=?, ends_at=?, kind=? WHERE id=?', [$plan, $end, $kind, $ws]);
    return $end;
}
function gateways(): array
{
    $g = [];
    if (conf('stripe_secret') !== '' && conf('stripe_on') === '1') $g[] = ['key' => 'stripe', 'name' => 'Card (Stripe)'];
    if (conf('razorpay_secret') !== '' && conf('razorpay_on') === '1') $g[] = ['key' => 'razorpay', 'name' => 'UPI, card, netbanking (Razorpay)'];
    if (conf('manual_on', '1') === '1') $g[] = ['key' => 'manual', 'name' => 'Bank transfer', 'text' => conf('manual_text')];
    return $g;
}
function price_for(array $p, string $period, string $coupon): array
{
    if (!in_array($period, ['month', 'year'], true)) throw new Fail('Choose monthly or yearly');
    $amt = (float) $p[$period]; $off = 0;
    if ($coupon !== '') {
        $c = crow('SELECT * FROM coupons WHERE code=? COLLATE NOCASE AND active=1', [$coupon]);
        if (!$c || ($c['max_uses'] && $c['used'] >= $c['max_uses']) || ($c['ends_at'] && $c['ends_at'] < substr(cnow(), 0, 10))) throw new Fail('This coupon is not valid');
        $off = round($amt * $c['percent'] / 100, 2); $coupon = $c['code'];
    }
    return ['price' => $amt, 'discount' => $off, 'total' => round($amt - $off, 2), 'coupon' => $coupon, 'currency' => conf('currency', 'USD')];
}
function minor(float $a, string $cur): int { return (int) round($a * (in_array($cur, ['JPY', 'KRW', 'VND', 'CLP', 'XAF', 'XOF', 'UGX'], true) ? 1 : 100)); }

function checkout(int $plan, string $period, string $coupon, string $gw, array $user, string $note = ''): array
{
    $p = crow('SELECT * FROM plans WHERE id=? AND active=1', [$plan]) ?? throw new Fail('Plan not found'); $x = price_for($p, $period, $coupon);
    if ($x['total'] > 0 && !in_array($gw, array_column(gateways(), 'key'), true)) throw new Fail('Choose a payment method');
    if ($x['total'] <= 0 && $x['price'] <= 0 && cval("SELECT 1 FROM payments WHERE workspace_id=? AND status='pending' AND gateway='manual'", [Ws::$id])) throw new Fail('A payment is already waiting for approval');
    $id = cinsert('payments', ['workspace_id' => Ws::$id, 'plan_id' => $plan, 'period' => $period, 'amount' => $x['total'], 'currency' => $x['currency'], 'gateway' => $x['total'] > 0 ? $gw : 'free', 'coupon' => $x['coupon'], 'note' => mb_substr($note, 0, 200), 'at' => cnow()]);
    if ($x['total'] <= 0) { settle($id); return ['done' => true]; }
    $back = base_url() . "/pay/$id"; $name = app_name() . ' ' . $p['name'] . ', 1 ' . $period;
    if ($gw === 'stripe') {
        [$c, , $j] = http('POST', (getenv('REACH_STRIPE') ?: 'https://api.stripe.com') . '/v1/checkout/sessions', ['Authorization: Bearer ' . conf('stripe_secret'), 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['mode' => 'payment', 'client_reference_id' => $id, 'customer_email' => $user['email'], 'success_url' => $back, 'cancel_url' => $back, 'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($x['currency']), 'unit_amount' => minor($x['total'], $x['currency']), 'product_data' => ['name' => $name]]]]]));
        if ($c !== 200 || empty($j['url'])) throw new Fail('Stripe: ' . ($j['error']['message'] ?? "code $c"), 502);
        cq('UPDATE payments SET ref=? WHERE id=?', [$j['id'], $id]); return ['url' => $j['url']];
    }
    if ($gw === 'razorpay') {
        [$c, , $j] = http('POST', (getenv('REACH_RAZORPAY') ?: 'https://api.razorpay.com') . '/v1/payment_links', ['Authorization: Basic ' . base64_encode(conf('razorpay_key') . ':' . conf('razorpay_secret')), 'Content-Type: application/json'],
            json_encode(['amount' => minor($x['total'], $x['currency']), 'currency' => $x['currency'], 'reference_id' => 'reach-' . $id . '-' . bin2hex(random_bytes(3)), 'description' => $name, 'customer' => ['name' => $user['name'], 'email' => $user['email']], 'callback_url' => $back, 'callback_method' => 'get']));
        if ($c !== 200 || empty($j['short_url'])) throw new Fail('Razorpay: ' . ($j['error']['description'] ?? "code $c"), 502);
        cq('UPDATE payments SET ref=? WHERE id=?', [$j['id'], $id]); return ['url' => $j['short_url']];
    }
    return ['pending' => true, 'text' => conf('manual_text')];
}
/** Ask the gateway itself. The browser's word is never enough. */
function verify_payment(array $p): bool
{
    if ($p['status'] !== 'pending' || $p['ref'] === '') return $p['status'] === 'paid';
    if ($p['gateway'] === 'stripe') {
        [$c, , $j] = http('GET', (getenv('REACH_STRIPE') ?: 'https://api.stripe.com') . '/v1/checkout/sessions/' . rawurlencode($p['ref']), ['Authorization: Bearer ' . conf('stripe_secret')]);
        $ok = $c === 200 && ($j['payment_status'] ?? '') === 'paid' && (int) ($j['amount_total'] ?? -1) === minor((float) $p['amount'], $p['currency']) && strtoupper($j['currency'] ?? '') === $p['currency'];
    } else {
        [$c, , $j] = http('GET', (getenv('REACH_RAZORPAY') ?: 'https://api.razorpay.com') . '/v1/payment_links/' . rawurlencode($p['ref']), ['Authorization: Basic ' . base64_encode(conf('razorpay_key') . ':' . conf('razorpay_secret'))]);
        $ok = $c === 200 && ($j['status'] ?? '') === 'paid' && (int) ($j['amount_paid'] ?? -1) >= minor((float) $p['amount'], $p['currency']) && ($j['currency'] ?? '') === $p['currency'];
    }
    if ($ok) settle((int) $p['id']);
    return $ok;
}
/** Marks a payment paid and extends the subscription, exactly once. */
function settle(int $id): void
{
    if (cq("UPDATE payments SET status='paid', paid_at=? WHERE id=? AND status='pending'", [cnow(), $id])->rowCount() !== 1) return;
    $p = crow('SELECT * FROM payments WHERE id=?', [$id]);
    if ($p['coupon']) cq('UPDATE coupons SET used=used+1 WHERE code=?', [$p['coupon']]);
    $end = add_time((int) $p['workspace_id'], (int) $p['plan_id'], '1 ' . $p['period'], 'paid');
    audit('Billing', "Payment #$id received, active until $end", (int) $p['workspace_id']);
    $u = crow('SELECT u.* FROM users u JOIN workspaces w ON w.owner_id=u.id WHERE w.id=?', [$p['workspace_id']]);
    if ($u) system_mail($u['email'], 'Payment received', "Thank you. We received {$p['currency']} " . number_format((float) $p['amount'], 2) . ". Your plan is active until $end.");
}
function check_pending_payments(): void
{
    foreach (crows("SELECT * FROM payments WHERE status='pending' AND gateway IN('stripe','razorpay') AND at>?", [cnow('-2 days')]) as $p) try { verify_payment($p); } catch (Fail) { }
}
/** Free access given by the platform owner to an email address. */
function apply_gift(array $user): bool
{
    $g = crow("SELECT * FROM gifts WHERE email=? AND used_at=''", [$user['email']]);
    $w = $g ? crow('SELECT * FROM workspaces WHERE owner_id=? ORDER BY id LIMIT 1', [$user['id']]) : null;
    if (!$w) return false;
    if (cq("UPDATE gifts SET used_at=?, workspace_id=? WHERE id=? AND used_at=''", [cnow(), $w['id'], $g['id']])->rowCount() !== 1) return false;
    $end = add_time((int) $w['id'], (int) $g['plan_id'], $g['years'] . ' year', 'gift');
    audit('Billing', "Free access applied until $end", (int) $w['id']);
    return true;
}
function give_free(string $email, int $plan, int $years): string
{
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new Fail('Enter a valid email');
    if ($years < 1 || $years > 50) throw new Fail('Choose 1 to 50 years');
    if (!cval('SELECT 1 FROM plans WHERE id=?', [$plan])) throw new Fail('Choose a plan');
    if (cval("SELECT 1 FROM gifts WHERE email=? AND used_at=''", [$email])) throw new Fail('This email already has free access waiting');
    cq('DELETE FROM gifts WHERE email=?', [$email]);
    cinsert('gifts', ['email' => $email, 'plan_id' => $plan, 'years' => $years, 'at' => cnow()]);
    $u = crow('SELECT * FROM users WHERE email=?', [$email]);
    return $u && apply_gift($u) ? 'applied' : 'waiting';
}
