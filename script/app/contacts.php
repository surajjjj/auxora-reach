<?php
/** Contacts: capture, import, store sync, segments. */

/**
 * Add or update one contact. Every way in (form, widget, API, CSV, paste, store, Claude) ends here,
 * so any number that arrives is in Contacts straight away.
 */
function save_contact(array $c): array
{
    $p = phone_e164($c['phone'] ?? ''); $e = filter_var(strtolower(trim((string) ($c['email'] ?? ''))), FILTER_VALIDATE_EMAIL) ?: '';
    if ($p === '' && $e === '') return ['id' => 0, 'new' => false];
    $old = ($p !== '' ? row('SELECT * FROM contacts WHERE phone=?', [$p]) : null) ?? ($e !== '' && $p === '' ? row('SELECT * FROM contacts WHERE email=?', [$e]) : null)
        ?? ($e !== '' ? row("SELECT * FROM contacts WHERE email=? AND phone=''", [$e]) : null);
    $tags = array_filter(array_map('clean_tag', is_array($c['tags'] ?? null) ? $c['tags'] : explode(',', (string) ($c['tags'] ?? ''))));
    if (!$old) {
        if ((int) val('SELECT COUNT(*) FROM contacts') >= plan_of(Ws::$row)['contacts']) throw new Fail('Your plan\'s contact limit is reached. Upgrade to add more.', 402);
        $id = insert('contacts', ['key' => $p ?: $e, 'name' => mb_substr(trim((string) ($c['name'] ?? '')), 0, 120), 'phone' => $p, 'email' => $e, 'city' => mb_substr(trim((string) ($c['city'] ?? '')), 0, 80), 'state' => mb_substr(trim((string) ($c['state'] ?? '')), 0, 80),
            'source' => $c['source'] ?? 'manual', 'tags' => ',' . implode(',', array_unique($tags)) . ($tags ? ',' : ''), 'mail_ok' => $e !== '' ? (int) !empty($c['mail_ok']) : 0, 'wa_ok' => $p !== '' ? (int) !empty($c['wa_ok']) : 0, 'at' => $c['at'] ?? now()]);
        return ['id' => $id, 'new' => true];
    }
    $set = [];
    foreach (['name', 'city', 'state'] as $k) if (trim((string) ($c[$k] ?? '')) !== '') $set[$k] = mb_substr(trim((string) $c[$k]), 0, 120);
    if ($p !== '' && $old['phone'] === '') { $set['phone'] = $p; $set['key'] = $p; }
    // Mail permission belongs to the address: a changed address brings its own.
    if ($e !== '' && $e !== $old['email']) { $set['email'] = $e; $set['mail_ok'] = (int) !empty($c['mail_ok']); }
    elseif (!empty($c['mail_ok']) || !empty($c['sync'])) $set['mail_ok'] = (int) !empty($c['mail_ok']);
    if (!empty($c['wa_ok'])) $set['wa_ok'] = 1;
    // A person who signs up again by themselves has opted back in.
    if (!empty($c['self'])) { if (!empty($c['mail_ok'])) $set['mail_out'] = 0; if (!empty($c['wa_ok'])) $set['wa_out'] = 0; }
    if ($tags) $set['tags'] = ',' . implode(',', array_unique([...array_filter(explode(',', $old['tags'])), ...$tags])) . ',';
    if ($set) q('UPDATE contacts SET ' . implode(',', array_map(fn($k) => "$k=?", array_keys($set))) . ' WHERE id=?', [...array_values($set), $old['id']]);
    return ['id' => (int) $old['id'], 'new' => false];
}
function clean_tag(string $t): string { return mb_substr(trim(preg_replace('/[^\p{L}\p{N} _-]/u', '', mb_strtolower($t))), 0, 40); }
function count_contacts(): void { cq('UPDATE workspaces SET contacts_n=? WHERE id=?', [(int) val('SELECT COUNT(*) FROM contacts'), Ws::$id]); }

/* ---------- stores ---------- */
function shopify(string $query, array $vars): array
{
    $shop = setting('shop'); $tok = setting('shopify_token'); $client = setting('shopify_client');
    if (!preg_match('/^[a-z0-9-]+\.myshopify\.com$/', $shop)) throw new Fail('Add your myshopify.com address first');
    $host = getenv('REACH_SHOPIFY') ?: "https://$shop";
    if ($client !== '' && setting('shopify_secret') !== '' && ($tok === '' || (int) setting('shopify_until', '0') < time() + 300)) {
        [$c, , $j] = http('POST', "$host/admin/oauth/access_token", ['Content-Type: application/x-www-form-urlencoded'], http_build_query(['grant_type' => 'client_credentials', 'client_id' => $client, 'client_secret' => setting('shopify_secret')]));
        if ($c !== 200 || empty($j['access_token'])) throw new Fail("Shopify did not accept the Client ID and secret (code $c)", 502);
        $tok = $j['access_token']; set_setting('shopify_token', $tok); set_setting('shopify_until', (string) (time() + (int) ($j['expires_in'] ?? 86399)));
    }
    if ($tok === '') throw new Fail('Shopify is not connected yet');
    for ($i = 0; $i < 6; $i++) {
        [$c, , $j] = http('POST', "$host/admin/api/" . setting('shopify_api', '2026-07') . '/graphql.json', ['Content-Type: application/json', "X-Shopify-Access-Token: $tok"], json_encode(['query' => $query, 'variables' => $vars]));
        if ($c === 429 || ($j['errors'][0]['extensions']['code'] ?? '') === 'THROTTLED') { sleep(2 + $i); continue; }
        if ($c !== 200 || !empty($j['errors'])) throw new Fail('Shopify: ' . (is_array($j['errors'] ?? null) ? ($j['errors'][0]['message'] ?? $c) : ($j['errors'] ?? $c)), 502);
        return $j['data'];
    }
    throw new Fail('Shopify is busy, please try again shortly', 502);
}
function sync_store(): int
{
    $n = 0;
    if (setting('shop') !== '' && setting('shopify_token') . setting('shopify_client') !== '') $n += sync_shopify();
    if (setting('woo_url') !== '' && setting('woo_key') !== '') $n += sync_woo();
    if ($n) recount();
    count_contacts();
    return $n;
}
function sync_shopify(): int
{
    $since = setting('synced_at'); $start = gmdate('Y-m-d\TH:i:s\Z', time() - 120); $after = null; $n = 0;
    do {
        $d = shopify('query($after:String,$q:String){ orders(first:100, after:$after, query:$q, sortKey:UPDATED_AT){ pageInfo{hasNextPage endCursor} nodes{ name createdAt displayFinancialStatus displayFulfillmentStatus cancelledAt paymentGatewayNames fulfillments(first:3){displayStatus} totalPriceSet{shopMoney{amount}} lineItems(first:1){nodes{title}} customer{firstName lastName defaultEmailAddress{emailAddress marketingState} defaultPhoneNumber{phoneNumber}} shippingAddress{firstName phone city province} } } }', ['after' => $after, 'q' => $since ? "updated_at:>='$since'" : null]);
        db()->beginTransaction();
        foreach ($d['orders']['nodes'] as $o) {
            $gw = strtolower(implode(' ', $o['paymentGatewayNames'])); $cod = (bool) preg_match('/cash on delivery|\bcod\b/', $gw); $c = $o['customer'] ?? []; $a = $o['shippingAddress'] ?? []; $t = strtotime($o['createdAt']);
            save_order(['name' => $o['name'], 'at' => date('Y-m-d H:i:s', $t), 'amount' => (float) $o['totalPriceSet']['shopMoney']['amount'], 'pay' => $cod ? 'COD' : 'PREPAID', 'source' => 'shopify',
                'state' => order_state((string) $o['displayFinancialStatus'], $o['displayFulfillmentStatus'] === 'FULFILLED', (bool) $o['cancelledAt'], array_column($o['fulfillments'], 'displayStatus'), $cod, $t), 'product' => $o['lineItems']['nodes'][0]['title'] ?? ''],
                ['name' => trim(($c['firstName'] ?? '') . ' ' . ($c['lastName'] ?? '')) ?: ($a['firstName'] ?? ''), 'email' => $c['defaultEmailAddress']['emailAddress'] ?? '', 'phone' => $c['defaultPhoneNumber']['phoneNumber'] ?? $a['phone'] ?? '', 'mail_ok' => ($c['defaultEmailAddress']['marketingState'] ?? '') === 'SUBSCRIBED', 'city' => $a['city'] ?? '', 'state' => $a['province'] ?? '']);
            $n++;
        }
        db()->commit();
        $after = $d['orders']['pageInfo']['endCursor'];
    } while ($d['orders']['pageInfo']['hasNextPage']);
    set_setting('synced_at', $start);
    return $n;
}
function sync_woo(): int
{
    $url = rtrim(setting('woo_url'), '/'); $since = setting('woo_synced_at'); $start = gmdate('Y-m-d\TH:i:s', time() - 120); $n = 0; $page = 1;
    $auth = 'Authorization: Basic ' . base64_encode(setting('woo_key') . ':' . setting('woo_secret'));
    do {
        [$c, , $j] = http('GET', "$url/wp-json/wc/v3/orders?" . http_build_query(['per_page' => 100, 'page' => $page, 'orderby' => 'id', 'order' => 'asc'] + ($since ? ['modified_after' => $since, 'dates_are_gmt' => 'true'] : [])), [$auth], null, true);
        if ($c !== 200 || !is_array($j)) throw new Fail('WooCommerce: ' . ($j['message'] ?? "code $c"), 502);
        db()->beginTransaction();
        foreach ($j as $o) {
            $cod = ($o['payment_method'] ?? '') === 'cod'; $t = strtotime(($o['date_created_gmt'] ?? $o['date_created']) . 'Z'); $s = $o['status']; $b = $o['billing'] ?? [];
            $state = match (true) { in_array($s, ['cancelled', 'failed'], true) => 'cancelled', $s === 'refunded' => 'refund', $s === 'completed' => 'delivered', default => $t > time() - 15 * 86400 ? 'open' : 'unknown' };
            save_order(['name' => 'WC-' . $o['number'], 'at' => date('Y-m-d H:i:s', $t), 'amount' => (float) $o['total'], 'pay' => $cod ? 'COD' : 'PREPAID', 'state' => $state, 'product' => $o['line_items'][0]['name'] ?? '', 'source' => 'woocommerce'],
                ['name' => trim(($b['first_name'] ?? '') . ' ' . ($b['last_name'] ?? '')), 'email' => $b['email'] ?? '', 'phone' => $b['phone'] ?? '', 'city' => $b['city'] ?? '', 'state' => $b['state'] ?? '', 'mail_ok' => false, 'keep' => 1]);
            $n++;
        }
        db()->commit(); $page++;
    } while (count($j) === 100);
    set_setting('woo_synced_at', $start);
    return $n;
}
/** returned = shipped and came back; unknown = old order without delivery proof, never used by automations */
function order_state(string $money, bool $shipped, bool $cancelled, array $ship, bool $cod, int $at): string
{
    if (in_array('NOT_DELIVERED', $ship, true) || ($cancelled && $shipped)) return 'returned';
    if ($cancelled || $money === 'VOIDED') return 'cancelled';
    if ($money === 'REFUNDED') return 'refund';
    if (in_array('DELIVERED', $ship, true) || ($cod && $money === 'PAID')) return 'delivered';
    if ($shipped && $money === 'PAID' && $at < time() - 12 * 86400) return 'delivered';
    return $at > time() - 15 * 86400 ? 'open' : 'unknown';
}
function save_order(array $o, array $person): void
{
    $person['source'] = $o['source']; $person['at'] = $o['at'];
    if (setting('store_wa_consent') === '1') $person['wa_ok'] = 1;
    if (empty($person['keep'])) $person['sync'] = 1;
    try { $id = save_contact($person)['id']; } catch (Fail $e) { if ($e->status === 402) return; throw $e; }
    if (!$id) return;
    q('INSERT INTO orders(name,contact_id,at,amount,pay,state,product,source) VALUES(?,?,?,?,?,?,?,?) ON CONFLICT(name) DO UPDATE SET contact_id=excluded.contact_id,amount=excluded.amount,pay=excluded.pay,state=excluded.state,product=excluded.product',
        [$o['name'], $id, $o['at'], $o['amount'], $o['pay'], $o['state'], $o['product'], $o['source']]);
}
function recount(): void
{
    q("UPDATE orders SET state='unknown' WHERE state='open' AND at<?", [ago(15)]);
    db()->exec("WITH t AS (SELECT contact_id, COUNT(*) n, SUM(state NOT IN('returned','cancelled','refund')) v, SUM(state='returned') r, SUM(state='cancelled') x, SUM(pay='COD') c, SUM(pay='PREPAID') p, SUM(CASE WHEN state NOT IN('returned','cancelled','refund') THEN amount ELSE 0 END) s, MIN(at) f FROM orders GROUP BY contact_id)
      UPDATE contacts SET orders_n=t.n, valid_n=t.v, rto_n=t.r, cancel_n=t.x, cod_n=t.c, pre_n=t.p, spent=t.s, first_at=t.f FROM t WHERE t.contact_id=contacts.id");
    db()->exec("UPDATE contacts SET (last_at,last_order,last_state,last_pay,last_product,last_amount)=(SELECT at,name,state,pay,product,amount FROM orders o WHERE o.contact_id=contacts.id ORDER BY at DESC, name DESC LIMIT 1) WHERE orders_n>0");
}

/* ---------- segments ---------- */
const SEGMENTS = [
    'all' => ['All contacts', '1=1'], 'leads' => ['Leads, no order yet', 'orders_n=0'], 'new' => ['New buyers, 30 days', 'valid_n=1 AND first_at>={30}'], 'one' => ['Ordered once', 'valid_n=1'],
    'repeat' => ['Repeat buyers', 'valid_n>=2'], 'vip' => ['VIP, 3+ orders', 'valid_n>=3'], 'lapsed' => ['Quiet for 45+ days', 'valid_n>0 AND last_at<{45}'], 'cod' => ['Cash on delivery', 'cod_n>0'], 'prepaid' => ['Prepaid', 'pre_n>0'],
    'returned' => ['Delivery returned', 'rto_n>0'], 'cancelled' => ['Cancelled an order', 'cancel_n>0'],
];
const RULES = ['orders_min' => 'valid_n>=%d', 'orders_max' => 'valid_n<=%d', 'spent_min' => 'spent>=%d', 'quiet_days' => 'last_at<{%d}', 'active_days' => 'last_at>={%d}', 'joined_days' => 'at>={%d}'];
function seg_sql(string $w): string { return preg_replace_callback('/\{(\d+)\}/', fn($m) => "'" . ago((int) $m[1]) . "'", $w); }
function seg_where(string $s): string
{
    if (isset(SEGMENTS[$s])) return seg_sql(SEGMENTS[$s][1]);
    if (str_starts_with($s, 'tag:')) return 'tags LIKE ' . db()->quote('%,' . str_replace(['%', ','], '', substr($s, 4)) . ',%');
    if (str_starts_with($s, 'city:')) return 'city LIKE ' . db()->quote(str_replace('%', '', substr($s, 5)) . '%');
    if (preg_match('/^s:(\d+)$/', $s, $m)) return rules_where(json_decode((string) val('SELECT rules FROM segments WHERE id=?', [$m[1]]), true) ?? throw new Fail('Segment not found'));
    throw new Fail("Segment \"$s\" not found");
}
function rules_where(array $rules): string
{
    $w = [];
    foreach ($rules as $r) {
        $k = $r['field'] ?? ''; $v = trim((string) ($r['value'] ?? ''));
        if ($v === '') continue;
        if (isset(RULES[$k])) $w[] = seg_sql(sprintf(RULES[$k], (int) $v));
        elseif ($k === 'tag') $w[] = seg_where("tag:$v");
        elseif ($k === 'city') $w[] = seg_where("city:$v");
        elseif ($k === 'source') $w[] = 'source=' . db()->quote($v);
        elseif ($k === 'product') $w[] = 'EXISTS(SELECT 1 FROM orders o WHERE o.contact_id=contacts.id AND o.product LIKE ' . db()->quote('%' . str_replace('%', '', $v) . '%') . ')';
        else throw new Fail('Unknown rule');
    }
    if (!$w) throw new Fail('Add at least one rule');
    return implode(' AND ', $w);
}
function seg_label(string $s): string
{
    if (preg_match('/^s:(\d+)$/', $s, $m)) return (string) (val('SELECT name FROM segments WHERE id=?', [$m[1]]) ?: 'Deleted segment');
    return SEGMENTS[$s][0] ?? ucfirst(str_replace(':', ': ', $s));
}
/** Offers need permission. Order updates only need a number that has not opted out. */
function reach_where(string $ch, string $kind = 'marketing'): string
{
    if ($ch === 'mail') return "email<>'' AND mail_ok=1 AND mail_out=0";
    return "phone<>'' AND wa_out=0" . ($kind === 'utility' ? '' : ' AND wa_ok=1');
}
