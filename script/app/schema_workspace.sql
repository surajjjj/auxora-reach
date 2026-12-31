-- step 1: first release
CREATE TABLE settings(k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE contacts(id INTEGER PRIMARY KEY, key TEXT UNIQUE, name TEXT DEFAULT '', phone TEXT DEFAULT '', email TEXT DEFAULT '', city TEXT DEFAULT '', state TEXT DEFAULT '', source TEXT DEFAULT 'manual', tags TEXT DEFAULT ',',
 mail_ok INT DEFAULT 0, wa_ok INT DEFAULT 0, mail_out INT DEFAULT 0, wa_out INT DEFAULT 0, notes TEXT DEFAULT '', at TEXT,
 orders_n INT DEFAULT 0, valid_n INT DEFAULT 0, rto_n INT DEFAULT 0, cancel_n INT DEFAULT 0, cod_n INT DEFAULT 0, pre_n INT DEFAULT 0,
 spent REAL DEFAULT 0, first_at TEXT, last_at TEXT, last_order TEXT, last_state TEXT, last_pay TEXT, last_product TEXT, last_amount REAL DEFAULT 0);
CREATE INDEX c_last ON contacts(last_at); CREATE INDEX c_at ON contacts(at); CREATE INDEX c_mail ON contacts(email); CREATE INDEX c_phone ON contacts(phone);
CREATE TABLE orders(name TEXT PRIMARY KEY, contact_id INT REFERENCES contacts(id) ON DELETE CASCADE, at TEXT, amount REAL, pay TEXT, state TEXT, product TEXT, source TEXT DEFAULT '');
CREATE INDEX o_c ON orders(contact_id, at); CREATE INDEX o_at ON orders(at);
CREATE TABLE segments(id INTEGER PRIMARY KEY, name TEXT, rules TEXT, at TEXT);
CREATE TABLE forms(id INTEGER PRIMARY KEY, title TEXT, intro TEXT, button TEXT, thanks TEXT, consent TEXT, color TEXT, tag TEXT, ask_email INT DEFAULT 1, ask_city INT DEFAULT 0, active INT DEFAULT 1, views INT DEFAULT 0, subs INT DEFAULT 0, at TEXT);
CREATE TABLE media(id INTEGER PRIMARY KEY, file TEXT, orig TEXT, mime TEXT, size INT, at TEXT);
CREATE TABLE templates(id INTEGER PRIMARY KEY, name TEXT, channel TEXT, kind TEXT DEFAULT 'marketing', subject TEXT DEFAULT '', body TEXT, button_text TEXT DEFAULT '', button_url TEXT DEFAULT '', media_id INT, wa_name TEXT DEFAULT '', wa_lang TEXT DEFAULT 'en', wa_status TEXT DEFAULT '', wa_params TEXT DEFAULT '[]', at TEXT);
CREATE TABLE campaigns(id INTEGER PRIMARY KEY, name TEXT, channel TEXT, template_id INT, segment TEXT, status TEXT, send_at TEXT, repeat TEXT DEFAULT '', total INT DEFAULT 0, by_whom TEXT, at TEXT);
CREATE TABLE automations(id INTEGER PRIMARY KEY, name TEXT, trigger TEXT, channel TEXT, template_id INT, enabled INT DEFAULT 0, day_from INT, day_to INT, cap INT, since TEXT);
CREATE TABLE queue(id INTEGER PRIMARY KEY, campaign_id INT, auto_id INT, contact_id INT REFERENCES contacts(id) ON DELETE CASCADE, channel TEXT, template_id INT, order_name TEXT DEFAULT '', status TEXT DEFAULT 'pending', error TEXT DEFAULT '', msg_id TEXT DEFAULT '', at TEXT, sent_at TEXT, delivered_at TEXT, read_at TEXT, clicked_at TEXT);
CREATE UNIQUE INDEX q_camp ON queue(campaign_id, contact_id) WHERE campaign_id IS NOT NULL;
CREATE UNIQUE INDEX q_auto ON queue(auto_id, contact_id, order_name) WHERE auto_id IS NOT NULL;
CREATE INDEX q_s ON queue(status, channel); CREATE INDEX q_c ON queue(contact_id, sent_at); CREATE INDEX q_m ON queue(msg_id); CREATE INDEX q_t ON queue(sent_at);
CREATE TABLE messages(id INTEGER PRIMARY KEY, contact_id INT REFERENCES contacts(id) ON DELETE CASCADE, dir TEXT, body TEXT, who TEXT DEFAULT '', msg_id TEXT DEFAULT '', at TEXT, seen INT DEFAULT 0);
CREATE UNIQUE INDEX m_id ON messages(msg_id) WHERE msg_id<>''; CREATE INDEX m_c ON messages(contact_id, id);
CREATE TABLE reviews(id INTEGER PRIMARY KEY, contact_id INT, name TEXT, stars INT, body TEXT, status TEXT DEFAULT 'new', at TEXT);
CREATE TABLE activity(id INTEGER PRIMARY KEY, at TEXT, who TEXT, what TEXT);
