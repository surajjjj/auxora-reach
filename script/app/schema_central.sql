-- step 1: first release
CREATE TABLE settings(k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE users(id INTEGER PRIMARY KEY, name TEXT, email TEXT UNIQUE, pass TEXT, super INT DEFAULT 0, active INT DEFAULT 1, verified INT DEFAULT 0, token TEXT DEFAULT '', token_until INT DEFAULT 0, at TEXT, seen_at TEXT);
CREATE TABLE plans(id INTEGER PRIMARY KEY, name TEXT, about TEXT, month REAL, year REAL, contacts INT, mail INT, wa INT, members INT, automations INT, claude INT DEFAULT 1, api INT DEFAULT 1, active INT DEFAULT 1, popular INT DEFAULT 0, sort INT DEFAULT 0);
CREATE TABLE workspaces(id INTEGER PRIMARY KEY, name TEXT, owner_id INT REFERENCES users(id), status TEXT DEFAULT 'active', plan_id INT, kind TEXT DEFAULT 'trial', ends_at TEXT, timezone TEXT DEFAULT 'UTC', currency TEXT DEFAULT 'USD', at TEXT, contacts_n INT DEFAULT 0, note TEXT DEFAULT '');
CREATE TABLE members(workspace_id INT, user_id INT, role TEXT, PRIMARY KEY(workspace_id,user_id));
CREATE TABLE payments(id INTEGER PRIMARY KEY, workspace_id INT, plan_id INT, period TEXT, amount REAL, currency TEXT, gateway TEXT, ref TEXT DEFAULT '', status TEXT DEFAULT 'pending', coupon TEXT DEFAULT '', note TEXT DEFAULT '', at TEXT, paid_at TEXT);
CREATE TABLE coupons(id INTEGER PRIMARY KEY, code TEXT UNIQUE, percent INT, max_uses INT DEFAULT 0, used INT DEFAULT 0, ends_at TEXT DEFAULT '', active INT DEFAULT 1);
CREATE TABLE gifts(id INTEGER PRIMARY KEY, email TEXT UNIQUE, plan_id INT, years INT, used_at TEXT DEFAULT '', workspace_id INT, at TEXT);
CREATE TABLE usage(workspace_id INT, month TEXT, mail INT DEFAULT 0, wa INT DEFAULT 0, PRIMARY KEY(workspace_id,month));
CREATE TABLE tickets(id INTEGER PRIMARY KEY, workspace_id INT, user_id INT, subject TEXT, status TEXT DEFAULT 'open', at TEXT, updated_at TEXT);
CREATE TABLE ticket_msgs(id INTEGER PRIMARY KEY, ticket_id INT, who TEXT, staff INT, body TEXT, at TEXT);
CREATE TABLE notices(id INTEGER PRIMARY KEY, title TEXT, body TEXT, active INT DEFAULT 1, at TEXT);
CREATE TABLE audit(id INTEGER PRIMARY KEY, at TEXT, who TEXT, what TEXT, workspace_id INT);
CREATE TABLE attempts(what TEXT, at INT);
CREATE INDEX att ON attempts(what,at); CREATE INDEX pay_w ON payments(workspace_id); CREATE INDEX mem_u ON members(user_id);
-- step 2: one-time sign-in links and payment ids from Auxora Control
CREATE TABLE sso(token TEXT PRIMARY KEY, workspace_id INT, who TEXT, until INT);
CREATE TABLE connect_done(id TEXT PRIMARY KEY, at TEXT);
