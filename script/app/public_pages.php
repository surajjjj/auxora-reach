<?php
/** Pages customers see: signup form, widget, unsubscribe, review, tracked links. */
function page(string $title, string $body, string $color = '#2b59e8', bool $frame = false): never
{
    if ($frame) header_remove('X-Frame-Options');
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . h($title) . '</title><link rel="icon" href="/assets/icon.svg"><style>*{box-sizing:border-box}body{margin:0;background:' . ($frame ? '#fff' : h($color)) . ';font:16px/1.5 system-ui,sans-serif;color:#1b2130}main{max-width:430px;margin:' . ($frame ? '0' : '7vh') . ' auto;background:#fff;border-radius:14px;padding:26px}h1{font-size:25px;line-height:1.15;margin:0 0 8px}p{margin:0 0 14px;color:#4a5367}label{display:block;font-weight:600;font-size:14px;margin-bottom:12px}input:not([type=checkbox]),textarea,select{display:block;width:100%;font:inherit;padding:11px;border:1px solid #c3c9d6;border-radius:8px;margin-top:4px}label.ok{display:flex;gap:9px;font-weight:400;align-items:flex-start}label.ok input{margin-top:4px;width:17px;height:17px;flex:none}button{width:100%;font:inherit;font-weight:700;background:' . h($color) . ';color:#fff;border:0;padding:13px;border-radius:8px;cursor:pointer}.no{position:absolute;left:-9999px}.err{color:#b3261e}</style><main>' . $body . '</main></html>';
    exit;
}
function signup_form(array $f, bool $embed): never
{
    $t = fn($k) => h($f[$k]); $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $ip = $_SERVER['REMOTE_ADDR'] ?? ''; try { too_many("form:$ip", 15, 600); } catch (Fail $e) { page($f['title'], '<h1>' . h($e->getMessage()) . '</h1>', $f['color'], $embed); } attempt("form:$ip");
        $phone = phone_e164($_POST['phone'] ?? ''); $mail = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
        if (($_POST['website'] ?? '') !== '') page($f['title'], '<h1>' . $t('thanks') . '</h1>', $f['color'], $embed); // hidden field, only bots fill it
        if ($phone === '') $err = 'Please enter a valid phone number.'; elseif (empty($_POST['ok'])) $err = 'Please tick the box to join.';
        else {
            if (!is_demo()) try { save_contact(['name' => $_POST['name'] ?? '', 'phone' => $phone ? "+$phone" : '', 'email' => $mail ?: '', 'city' => $_POST['city'] ?? '', 'source' => $embed ? 'widget' : 'form', 'tags' => $f['tag'], 'mail_ok' => (bool) $mail, 'wa_ok' => 1, 'self' => 1]); q('UPDATE forms SET subs=subs+1 WHERE id=?', [$f['id']]); count_contacts(); } catch (Fail $e) { note('Form', 'A signup was lost: ' . $e->getMessage()); page($f['title'], '<h1>Please try again later</h1>', $f['color'], $embed); }
            page($f['title'], '<h1>' . $t('thanks') . '</h1>', $f['color'], $embed);
        }
    } elseif (!is_demo()) q('UPDATE forms SET views=views+1 WHERE id=?', [$f['id']]);
    $v = fn($k) => h($_POST[$k] ?? '');
    page($f['title'], '<h1>' . $t('title') . '</h1><p>' . $t('intro') . '</p>' . ($err ? '<p class="err" role="alert">' . $err . '</p>' : '') . '<form method="post"><label>Name<input name="name" maxlength="80" autocomplete="name" value="' . $v('name') . '"></label><label>WhatsApp number<input name="phone" type="tel" required autocomplete="tel" value="' . $v('phone') . '"></label>' . ($f['ask_email'] ? '<label>Email (optional)<input name="email" type="email" autocomplete="email" value="' . $v('email') . '"></label>' : '') . ($f['ask_city'] ? '<label>City<input name="city" maxlength="60" value="' . $v('city') . '"></label>' : '') . '<label class="no" aria-hidden="true">Website<input name="website" tabindex="-1" autocomplete="off"></label><label class="ok"><input type="checkbox" name="ok" value="1" required><span>' . $t('consent') . '</span></label><button>' . $t('button') . '</button></form>', $f['color'], $embed);
}
function widget_js(array $f): never
{
    header('Content-Type: application/javascript; charset=utf-8'); header('Cache-Control: public, max-age=300'); header('Cross-Origin-Resource-Policy: cross-origin');
    $c = json_encode(['url' => base_url() . '/f/' . Ws::$id . '-' . $f['id'] . '?embed=1', 'color' => $f['color'], 'text' => $f['button'], 'title' => $f['title']], JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    echo "(function(){var c=$c,d=document,b=d.createElement('button'),f;b.textContent=c.text;b.style.cssText='position:fixed;right:20px;bottom:20px;z-index:99998;background:'+c.color+';color:#fff;border:0;border-radius:30px;padding:14px 22px;font:700 16px system-ui,sans-serif;cursor:pointer;box-shadow:0 6px 20px rgba(0,0,0,.25)';b.onclick=function(){if(f){f.hidden=!f.hidden;return}f=d.createElement('iframe');f.src=c.url;f.title=c.title;f.style.cssText='position:fixed;right:20px;bottom:84px;width:min(390px,calc(100vw - 40px));height:min(560px,calc(100vh - 120px));border:0;border-radius:14px;background:#fff;z-index:99999;box-shadow:0 10px 40px rgba(0,0,0,.3)';d.body.appendChild(f)};function go(){d.body.appendChild(b)}d.body?go():d.addEventListener('DOMContentLoaded',go)})();";
    exit;
}
function public_link(string $what, int $ws, int $id, string $sig): never
{
    if (!hash_equals(sign("$what:$ws:$id"), $sig)) page('Link', '<h1>This link is not valid</h1>'); use_ws($ws); $post = $_SERVER['REQUEST_METHOD'] === 'POST'; $biz = Ws::$row['name'];
    if ($what === 'c') {
        $x = row('SELECT q.contact_id, q.order_name, t.button_url FROM queue q JOIN templates t ON t.id=q.template_id WHERE q.id=?', [$id]); $c = $x ? row('SELECT * FROM contacts WHERE id=?', [$x['contact_id']]) : null; $url = $c ? fill($x['button_url'], $c) : '';
        if (!is_demo()) q('UPDATE queue SET clicked_at=COALESCE(clicked_at,?) WHERE id=?', [now(), $id]); header('Location: ' . (preg_match('#^https?://#', $url) ? $url : base_url())); exit;
    }
    if ($what === 'u') { if ($post) { if (!is_demo()) q('UPDATE contacts SET mail_out=1 WHERE id=?', [$id]); page('Unsubscribed', '<h1>You are unsubscribed</h1><p>' . h($biz) . ' will not send you offers by mail.</p>'); } page('Unsubscribe', '<h1>Stop mails from ' . h($biz) . '?</h1><form method="post"><button>Yes, unsubscribe me</button></form>'); }
    if ($post) {
        if (!is_demo()) { q("DELETE FROM reviews WHERE contact_id=? AND status='new'", [$id]); insert('reviews', ['contact_id' => $id, 'name' => first_name((string) val('SELECT name FROM contacts WHERE id=?', [$id])), 'stars' => max(1, min(5, (int) ($_POST['stars'] ?? 5))), 'body' => mb_substr(trim($_POST['body'] ?? ''), 0, 1500), 'at' => now()]); }
        page('Thank you', '<h1>Thank you!</h1><p>Your review reached ' . h($biz) . '.</p>');
    }
    page('Review', '<h1>How was your order?</h1><form method="post"><label>Rating<select name="stars"><option value="5">5, excellent</option><option value="4">4, good</option><option value="3">3, okay</option><option value="2">2, not great</option><option value="1">1, bad</option></select></label><label>Your review<textarea name="body" rows="5" maxlength="1500" required></textarea></label><button>Send review</button></form>');
}
