#!/usr/bin/env python3
"""Exercise the actual PHP application with isolated database/files and cookies.

Defaults to SQLite for CI. PWG_TEST_MYSQL_DSN, PWG_TEST_MYSQL_USER and
PWG_TEST_MYSQL_PASSWORD can target a NEW EMPTY disposable MySQL test database.
Never supply production credentials. The fixture creates its own cable table.
"""
import base64
import hashlib
import html
import http.cookiejar
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import subprocess
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import zlib

ROOT = Path(__file__).resolve().parents[1]
PHP = os.environ.get('PWG_TEST_PHP', 'php')
checks = 0


def check(condition, description):
    global checks
    if not condition:
        raise AssertionError(description)
    checks += 1
    print('PASS:', description, flush=True)


class Client:
    def __init__(self, origin):
        self.origin = origin
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))

    def request(self, path='/portal/', data=None, multipart=None):
        headers = {}
        if multipart:
            boundary = 'PWGTest' + secrets.token_hex(10)
            body = bytearray()
            for key, value in multipart[0].items():
                body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="{key}"\r\n\r\n{value}\r\n'.encode())
            body.extend(f'--{boundary}\r\nContent-Disposition: form-data; name="document"; filename="qualification.pdf"\r\nContent-Type: application/pdf\r\n\r\n'.encode())
            body.extend(multipart[1])
            body.extend(f'\r\n--{boundary}--\r\n'.encode())
            headers['Content-Type'] = 'multipart/form-data; boundary=' + boundary
            data = bytes(body)
        elif data is not None:
            data = urllib.parse.urlencode(data, doseq=True).encode()
        request = urllib.request.Request(self.origin + path, data=data, headers=headers)
        try:
            response = self.opener.open(request, timeout=10)
        except urllib.error.HTTPError as error:
            response = error
        with response:
            return response.status, response.read(), response.headers, response.geturl()

    def get(self, page='login', **params):
        return self.request('/portal/?' + urllib.parse.urlencode({'page': page, **params}))

    def post(self, action, page='login', **values):
        status, body, _, _ = self.get(page)
        match = re.search(rb'name="csrf" value="([a-f0-9]+)"', body)
        if not match:
            raise AssertionError(f'No CSRF form on {page}; status={status}; body={body[:500]!r}')
        return self.request('/portal/?' + urllib.parse.urlencode({'page': page}), {'csrf': match[1].decode(), 'action': action, **values})


with tempfile.TemporaryDirectory(prefix='pwg-portal-tests-') as temporary:
    temp = Path(temporary)
    admin_password = secrets.token_urlsafe(24)
    customer_password = secrets.token_urlsafe(24)
    mysql = os.environ.get('PWG_TEST_MYSQL_DSN')
    dsn = mysql or 'sqlite:' + str(temp / 'portal.sqlite')
    config_data = {
        'portal_environment': 'test', 'portal_test_dsn': dsn,
        'username': os.environ.get('PWG_TEST_MYSQL_USER', ''),
        'password': os.environ.get('PWG_TEST_MYSQL_PASSWORD', ''),
        'portal_storage': str(temp / 'private-files'),
        'rfq_test_outbox': str(temp / 'rfq-mail.jsonl'),
    }
    measurement_dir = temp / 'measurements'
    measurement_dir.mkdir()
    config_data['portal_test_measurements'] = str(measurement_dir)
    (measurement_dir / 'TEST-A.json').write_text(json.dumps({
        'measured_at':'2026-12-01 09:30','metadata':{'conditions':'Room temperature, installed test fixture','source_folder':'PRIVATE-DRIVE-FOLDER'},
        'raw':{'s11.s1p':'DO-NOT-EXPORT-RAW'},'calibration':{'raw':'DO-NOT-EXPORT-CALIBRATION'},
        'plots':{'tdr':[[i*0.1, 50+1.6*((i%15)-7)/7] for i in range(50)],
                 's11':[[i*0.25, -24-(i%9)*2.1] for i in range(48)],
                 's22':[[i*0.25, None if i==25 else -27-(i%6)*2] for i in range(48)]},
    }))
    (measurement_dir / 'TEST-B.json').write_text(json.dumps({'plots':{'s11':[[1,-21],[2,-32]]},'metadata':{'conditions':'PRIVATE-OTHER-CUSTOMER'}}))
    config_path = temp / 'config.php'
    config_script = r'''$v=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $v['config']['admin_password_hash']=password_hash($v['admin'], PASSWORD_DEFAULT);
    file_put_contents($v['path'], "<?php\nreturn ".var_export($v['config'],true).";\n");'''
    subprocess.run([PHP, '-r', config_script], input=json.dumps({'config': config_data, 'admin': admin_password, 'path': str(config_path)}).encode(), check=True, capture_output=True)
    os.chmod(config_path, 0o600)
    db_script = r'''$v=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $c=require $v['config']; $db=new PDO($c['portal_test_dsn'],$c['username'],$c['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
    if($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite')$db->exec('PRAGMA foreign_keys=ON');
    $s=$db->prepare($v['sql']);$s->execute($v['params']);echo json_encode($s->fetchAll(),JSON_THROW_ON_ERROR);'''

    def database(sql, params=None):
        result = subprocess.run([PHP, '-r', db_script], input=json.dumps({'config': str(config_path), 'sql': sql, 'params': params or []}).encode(), check=True, capture_output=True)
        return json.loads(result.stdout)

    database('CREATE TABLE pwg_cables (id INTEGER PRIMARY KEY' + (' AUTO_INCREMENT' if mysql else ' AUTOINCREMENT') + ',serial_number VARCHAR(32) NOT NULL UNIQUE,model_number VARCHAR(64),length_mm INTEGER,status VARCHAR(24),public_token VARCHAR(32))')
    database('INSERT INTO pwg_cables (serial_number,model_number,length_mm,status,public_token) VALUES (?,?,?,?,?)', ['TEST-A', 'C1-TEST', 250, 'passed', 'a' * 32])
    database('INSERT INTO pwg_cables (serial_number,model_number,length_mm,status,public_token) VALUES (?,?,?,?,?)', ['TEST-B', 'C1-TEST', 350, 'testing', 'b' * 32])
    database('INSERT INTO pwg_cables (serial_number,model_number,length_mm,status,public_token) VALUES (?,?,?,?,?)', ['TEST-C', 'C1-CLAIM', 500, 'passed', 'c' * 32])
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    env = {**os.environ, 'PWG_PORTAL_CONFIG': str(config_path)}
    (temp / 'sessions').mkdir(mode=0o700)
    server_log = (temp / 'server.log').open('wb')
    server = subprocess.Popen([PHP, '-d', 'session.save_path=' + str(temp / 'sessions'), '-d', 'log_errors=1', '-S', f'127.0.0.1:{port}', '-t', str(ROOT)], env=env, stdout=server_log, stderr=subprocess.STDOUT)
    origin = f'http://127.0.0.1:{port}'
    try:
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', port), timeout=.1):
                    break
            except OSError:
                if server.poll() is not None:
                    raise RuntimeError('PHP server stopped before startup')
                time.sleep(.05)
        anonymous = Client(origin)
        status, body, headers, _ = anonymous.get()
        check(status == 200 and b'Welcome back' in body, 'Portal starts with the existing configuration and creates only its own tables')
        if mysql:
            portal_collation = database("SHOW FULL COLUMNS FROM pwg_portal_assignments LIKE 'serial_number'")[0]['Collation']
            legacy_collation = 'utf8mb4_unicode_ci' if portal_collation != 'utf8mb4_unicode_ci' else 'utf8mb4_general_ci'
            database('ALTER TABLE pwg_cables MODIFY serial_number VARCHAR(32) CHARACTER SET utf8mb4 COLLATE ' + legacy_collation + ' NOT NULL')
            check(database("SHOW FULL COLUMNS FROM pwg_cables LIKE 'serial_number'")[0]['Collation'] != portal_collation, 'Legacy catalog and portal assignments use different MariaDB collations')
        database('DROP TABLE pwg_portal_cable_requests')
        database('DROP TABLE pwg_portal_rfq')
        database('DROP TABLE pwg_portal_quote_terms')
        database('DELETE FROM pwg_portal_schema WHERE version>=2')
        check(anonymous.get()[0] == 200 and database('SELECT MAX(version) AS version FROM pwg_portal_schema')[0]['version'] == 4
              and database('SELECT * FROM pwg_portal_cable_requests') == [], 'Existing v1 databases add the request table without changing cable records')
        check('no-store' in headers['Cache-Control'] and headers['Referrer-Policy'] == 'no-referrer', 'Private pages disable caching and referrers')
        check('HttpOnly' in headers.get('Set-Cookie', '') and 'SameSite=Lax' in headers.get('Set-Cookie', ''), 'Session cookies are HttpOnly and SameSite')
        check('script-src' in headers['Content-Security-Policy'], 'Portal applies its content security policy')
        status, body, _, _ = anonymous.request('/portal/?page=login', {'action': 'admin_customer', 'csrf': 'forged', 'status': 'approved'})
        check(status == 403 and b'expired' in body, 'Forged CSRF tokens cannot change access')
        status, body, _, _ = anonymous.post('admin_customer', status='approved', customer_id='a' * 32)
        check(status == 403 and b'Staff sign-in is required' in body, 'Anonymous callers cannot invoke administrator actions: ' + str((status, re.findall(rb'<div class="notice error"[^>]*>(.*?)</div>', body))))
        check('admin-login' in anonymous.get('admin')[3], 'Staff pages require authentication')
        for name, email in [('Alice', 'alice@example.test'), ('Bob', 'bob@example.test')]:
            status, body, _, _ = anonymous.post('register', page='register', name=name, company=name + ' Laboratory', email=email, password=customer_password, password_confirm=customer_password, status='approved', role='admin')
            check(status == 200 and b'request has been received' in body, f'{name} can register without gaining privileged access')
        customers = {row['email']: row for row in database('SELECT * FROM pwg_portal_customers')}
        alice = customers['alice@example.test']['id']; bob = customers['bob@example.test']['id']
        check(all(row['status'] == 'pending' for row in customers.values()), 'Registration ignores spoofed approval and role fields')
        client_a = Client(origin); client_b = Client(origin)
        check('pending' in client_a.post('login', email='alice@example.test', password=customer_password)[3], 'Pending customers can sign in to an approval notice')
        check('pending' in client_a.get('documents')[3], 'Pending customers cannot view documents')
        check('pending' in client_a.get('quote-request')[3] and 'pending' in client_a.post('quote_request',page='pending',subject='test',details='test')[3]
              and not database('SELECT id FROM pwg_portal_tickets'), 'Pending customers cannot open or submit a quote request')
        check('pending' in client_a.post('cable_request', page='pending', serial_number='TEST-C')[3]
              and not database('SELECT * FROM pwg_portal_cable_requests'), 'Pending accounts cannot request a cable')
        admin = Client(origin)
        admin_login_url = admin.post('admin_login', page='admin-login', password=admin_password)[3]
        check(urllib.parse.parse_qs(urllib.parse.urlparse(admin_login_url).query).get('page') == ['admin'], 'Staff sign-in reuses the existing administrator password')
        for customer in [alice, bob]:
            response = admin.post('admin_customer', page='admin', customer_id=customer, status='approved')
            check(response[0] == 200 and b'Customer access updated' in response[1], 'Staff can approve customer access')
        check('dashboard' in client_a.post('login', email='alice@example.test', password=customer_password)[3], 'Approved customers reach their dashboard')
        check('dashboard' in client_b.post('login', email='bob@example.test', password=customer_password)[3], 'A separate customer signs in independently')
        cards = re.findall(rb'<a class="stat" href="([^"]+)"><span>([^<]+)</span><strong>0</strong>', client_a.get('dashboard')[1])
        expected = {'Orders': ('orders', b'No orders assigned yet'), 'Cables': ('cables', b'Assigned cables'),
                    'Documents': ('documents', b'No documents yet'), 'Support requests': ('support', b'New support request')}
        check({label.decode() for _, label in cards} == set(expected), 'All four dashboard totals are links, even at zero')
        for url, label in cards:
            page, heading = expected[label.decode()]
            path = html.unescape(url.decode())
            status, content, _, _ = client_a.request(path)
            check(path == '/portal/?page=' + page and status == 200 and heading in content, f'{label.decode()} card opens its customer section')
        for customer, number, po in [(alice, 'ORDER-A', 'PO-A'), (bob, 'ORDER-B', 'PO-B')]:
            status, body, _, _ = admin.post('admin_order', page='admin-orders', customer_id=customer, order_number=number, customer_po=po, status='in_production', currency='EUR', total='2400.00', estimated_ship_date='2027-01-15', tracking_url='', notes='Customer-facing note')
            check(status == 200 and b'Order saved' in body, f'Staff can create {number}')
        orders = {row['order_number']: row['id'] for row in database('SELECT id,order_number FROM pwg_portal_orders')}
        for customer, serial, order in [(alice, 'TEST-A', orders['ORDER-A']), (bob, 'TEST-B', orders['ORDER-B'])]:
            status, body, _, _ = admin.post('admin_assign', page='admin-cables', customer_id=customer, serial_number=serial, order_id=order)
            check(status == 200 and b'Cable assigned' in body, 'Existing cable records can be assigned to a customer and order')
        status, body, _, _ = admin.post('admin_assign', page='admin-cables', customer_id=alice, serial_number='TEST-B', order_id=orders['ORDER-B'])
        check(b'order must belong' in body and len(database('SELECT * FROM pwg_portal_assignments')) == 2, 'Assignment rejects an order belonging to another customer')
        body = client_a.get('orders')[1]
        check(b'ORDER-A' in body and b'ORDER-B' not in body, 'Customers see only their own order list')
        check(client_a.get('order', id=orders['ORDER-B'])[0] == 404, 'Direct access to another customer order is denied')
        actions = client_a.get('cables')[1]
        quotes = re.search(rb'<a class="button secondary" href="([^"]+)">Request a Quote for Another Cable</a>', actions)
        check(b'Register a Cable' in actions and b'Already have a PWG cable?' in actions and quotes is not None, 'The Cables page distinguishes registration from requesting a quote')
        status, body, _, _ = client_a.request(html.unescape(quotes[1].decode()))
        check(status == 200 and b'Configure a C1 cable' in body and b'value="alice@example.test" readonly' in body, 'The Cables quote link opens the configurator with the signed-in customer')
        body = client_a.get('cables')[1]
        check(b'TEST-A' in body and b'TEST-B' not in body and ('/c/' + 'a' * 32).encode() in body, 'Customers see only their assigned cables with existing QR-token links')
        check(b'class="button primary small" href="/c/' + b'a' * 32 + b'">View Cable</a>' in body, 'Assigned cable record uses a primary button and preserves the existing link')
        dashboard = client_a.get('dashboard')[1]
        check(b'TEST-A' in dashboard and b'TEST-B' not in dashboard and b'#request-cable' in dashboard, 'Dashboard shows assigned serials and a request link without exposing other customers’ cables')
        status, body, _, _ = admin.post('admin_assign', page='admin-cables', customer_id=alice, serial_number='TEST-C', order_id='')
        check(status == 200 and b'Cable assigned' in body and b'TEST-C' in client_a.get('dashboard')[1] and b'TEST-C' in client_a.get('cables')[1] and b'TEST-C' not in client_b.get('cables')[1], 'Staff assignment appears on both customer pages even without an order')
        admin.post('admin_unassign', page='admin-cables', customer_id=alice, serial_number='TEST-C')
        # Reattach TEST-C, for which no measurements exist, to test selected vs all.
        admin.post('admin_assign', page='admin-cables', customer_id=alice, serial_number='TEST-C', order_id='')
        def pdf_parts(pdf):
            pieces = []
            for match in re.finditer(rb'<< /Length (\d+) /Filter /FlateDecode [^\n]*>>\nstream\n', pdf):
                pieces.append(zlib.decompress(pdf[match.end():match.end()+int(match[1])]))
            return b'\n'.join(pieces)
        status, pdf, headers, _ = client_a.post('cable_measurement_pdf', page='cables',scope='selected',**{'serials[]':'TEST-A'})
        check(status==200 and headers['Content-Type']=='application/pdf' and headers['Content-Disposition'].startswith('attachment;')
              and 'no-store' in headers['Cache-Control'] and pdf.startswith(b'%PDF-1.7') and pdf.endswith(b'%%EOF\n'),
              'Selected cables produce one private PDF attachment')
        parts = pdf_parts(pdf)
        check(b'TEST-A' in parts and b'TDR impedance' in parts and b'S11 reflection' in parts and b'S22 reflection' in parts
              and b'tdr,0,ns,' in parts.lower() and b'/EmbeddedFiles' in pdf and b'Room temperature' in parts
              and b'TEST-C' not in parts and b'TEST-B' not in parts and b'PRIVATE-' not in parts and b'DO-NOT-EXPORT' not in parts,
              'The PDF includes charts and full published numeric traces but excludes internal data and other cables')
        status, pdf, headers, _ = client_a.post('cable_measurement_pdf', page='cables',scope='all')
        parts=pdf_parts(pdf)
        check(status==200 and b'TEST-A' in parts and b'TEST-C' in parts and b'No published test measurements' in parts
              and b'TEST-B' not in parts and b'PRIVATE-OTHER-CUSTOMER' not in parts,
              'Download All limits scope to the account and labels cables without tests')
        if os.environ.get('PWG_TEST_EXPORT_SAMPLE'):
            Path(os.environ['PWG_TEST_EXPORT_SAMPLE']).write_bytes(pdf)
        check(client_a.post('cable_measurement_pdf', page='cables',scope='selected',**{'serials[]':['TEST-A','TEST-B']})[0]==403,
              'A mixed selected set containing an unassigned cable is rejected')
        check(client_a.request('/portal/?page=cables', {'action':'cable_measurement_pdf','scope':'all','csrf':'invalid'})[0]==403,
              'PDF export enforces CSRF protection')
        check(b'Select at least one cable' in client_a.post('cable_measurement_pdf', page='cables',scope='selected')[1],
              'An empty selection is handled without creating a PDF')
        check('login' in anonymous.get('cables')[3], 'Cable downloads require a signed-in customer')
        admin.post('admin_unassign', page='admin-cables', customer_id=alice, serial_number='TEST-C')
        check(b'TEST-C' not in client_a.get('dashboard')[1], 'Unassigning a cable also removes it from the dashboard')
        prefill = admin.get('admin-cables', serial='TEST-C')[1]
        check(b'list="cable-serials" value="TEST-C"' in prefill, 'Cable catalog can open the assignment form with the serial prefilled')
        check('login' in anonymous.get('cables')[3], 'Anonymous users cannot open cable requests')
        check(client_a.request('/portal/?page=cables', {'csrf':'wrong', 'action':'cable_request', 'serial_number':'TEST-C'})[0] == 403, 'Customer cable requests enforce CSRF protection')
        status, body, _, _ = client_a.post('cable_request', page='cables', serial_number='test-c', customer_id=bob, status='approved')
        request = database('SELECT * FROM pwg_portal_cable_requests')[0]
        check(status == 200 and b'Request sent' in body and b'Pending' in body and request['customer_id'] == alice and request['serial_number'] == 'TEST-C' and request['status'] == 'pending', 'A cable request is normalized and stays pending for the logged-in account')
        check(b'C1-CLAIM' not in body and ('/c/' + 'c'*32).encode() not in body and b'TEST-C' not in client_b.get('cables')[1], 'A pending request exposes no cable data or token to either customer')
        client_a.post('cable_request', page='cables', serial_number='TEST-C')
        check(len(database('SELECT * FROM pwg_portal_cable_requests')) == 1, 'Duplicate serial requests do not create duplicate records')
        check(client_a.post('admin_cable_review', page='cables', request_id=request['id'], decision='approved')[0] == 403, 'A customer cannot approve a cable request')
        check(b'Alice Laboratory' in admin.get('admin-cables')[1] and b'Approve and assign' in admin.get('admin-cables')[1], 'Staff see the requesting account in the review queue')
        status, body, _, _ = admin.post('admin_cable_review', page='admin-cables', request_id=request['id'], decision='approved')
        check(status == 200 and b'Request approved and cable assigned' in body and b'C1-CLAIM' in client_a.get('cables')[1] and b'C1-CLAIM' in client_a.get('dashboard')[1] and b'C1-CLAIM' not in client_b.get('cables')[1], 'Approval assigns the cable to the requester and only that account')
        status, body, _, _ = admin.post('admin_cable_review', page='admin-cables', request_id=request['id'], decision='declined')
        check(b'no longer pending' in body and database('SELECT status FROM pwg_portal_cable_requests WHERE id=?', [request['id']])[0]['status'] == 'approved', 'A second review cannot reverse a decision')
        status, body, _, _ = client_a.post('cable_request', page='cables', serial_number='NO-SUCH-CABLE')
        check(status == 200 and b'Request sent' in body and b'No matching cable record' not in body, 'Customer requests do not reveal whether an unassigned serial exists')
        unknown = database('SELECT id FROM pwg_portal_cable_requests WHERE serial_number=?', ['NO-SUCH-CABLE'])[0]['id']
        status, body, _, _ = admin.post('admin_cable_review', page='admin-cables', request_id=unknown, decision='approved')
        check(b'Select a serial number that exists' in body and database('SELECT status FROM pwg_portal_cable_requests WHERE id=?', [unknown])[0]['status'] == 'pending'
              and not database('SELECT serial_number FROM pwg_portal_assignments WHERE serial_number=?', ['NO-SUCH-CABLE']), 'Approval of a missing cable leaves the request pending and grants nothing')
        admin.post('admin_cable_review', page='admin-cables', request_id=unknown, decision='declined')
        check(b'Declined' in client_a.get('cables')[1], 'Staff can decline a request and the requesting customer sees the status')
        qr_token = 'd' * 32
        qr_label = 'https://pwgquantum.com/c/' + qr_token
        database('INSERT INTO pwg_cables (serial_number,model_number,length_mm,status,public_token) VALUES (?,?,?,?,?)',
                 ['TEST-QR', 'C1-QR', 300, 'passed', qr_token])
        form = client_a.get('cables')[1]
        check(b'Scan QR Code' in form and b'Read a QR Code from a Photo' in form
              and b'cable-scan.js' in form and b'jsqr-1.4.0.js' in form,
              'The signed-in registration form provides a camera and photo QR scanner')
        check(client_a.request('/portal/?page=cables', {'csrf':'wrong', 'action':'cable_request', 'cable_qr':qr_label})[0] == 403,
              'QR registration obeys the same CSRF protection as serial registration')
        for bad_label in ('https://unrelated.example/c/' + qr_token, 'https://pwgquantum.com/c/' + 'e' * 32):
            rejected = client_a.post('cable_request', page='cables', cable_qr=bad_label, serial_number='TEST-QR')[1]
            check(b'Scan a PWG cable label or enter the printed serial number' in rejected
                  and not database('SELECT id FROM pwg_portal_cable_requests WHERE serial_number=?', ['TEST-QR']),
                  'Unknown or non-PWG QR labels do not fall through to a serial or create a request')
        status, scanned, _, _ = client_a.post('cable_request', page='cables', cable_qr=qr_label,
                                             serial_number='TEST-B', customer_id=bob, status='approved')
        row = database('SELECT * FROM pwg_portal_cable_requests WHERE serial_number=?', ['TEST-QR'])[0]
        check(status == 200 and b'Request sent to PWG for review' in scanned and row['status'] == 'pending'
              and row['customer_id'] == alice and b'C1-QR' not in scanned and qr_token.encode() not in scanned
              and not database('SELECT serial_number FROM pwg_portal_assignments WHERE serial_number=?', ['TEST-QR']),
              'Scanning sends a pending request for the signed-in account, not an assignment or disclosure')
        client_a.post('cable_request', page='cables', cable_qr=qr_label + '/report')
        check(len(database('SELECT id FROM pwg_portal_cable_requests WHERE serial_number=?', ['TEST-QR'])) == 1,
              'A second scan, including a QR report link, does not duplicate the request')
        admin.post('admin_cable_review', page='admin-cables', request_id=row['id'], decision='approved')
        check(b'C1-QR' in client_a.get('cables')[1] and b'C1-QR' not in client_b.get('cables')[1],
              'A QR registration becomes visible only after staff approve it for the requesting account')
        admin.post('admin_unassign', page='admin-cables', customer_id=alice, serial_number='TEST-QR')
        database('DELETE FROM pwg_cables WHERE serial_number=?', ['TEST-QR'])
        pdf = b'%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n'
        for customer, order, title in [(alice, orders['ORDER-A'], 'Alice report'), (bob, orders['ORDER-B'], 'Bob report')]:
            csrf = re.search(rb'name="csrf" value="([a-f0-9]+)"', admin.get('admin-documents')[1])[1].decode()
            status, body, _, _ = admin.request('/portal/?page=admin-documents', multipart=({'csrf': csrf, 'action': 'admin_document', 'customer_id': customer, 'order_id': order, 'title': title, 'category': 'Test report'}, pdf))
            check(status == 200 and b'Document uploaded' in body, 'Staff can upload a PDF into private document storage')
        documents = {row['title']: row for row in database('SELECT * FROM pwg_portal_documents')}
        body = client_a.get('documents')[1]
        check(b'Alice report' in body and b'Bob report' not in body, 'Document listings are restricted to the customer')
        own_document = documents['Alice report']; other_document = documents['Bob report']
        status, content, headers, _ = client_a.get('download', id=own_document['id'])
        check(status == 200 and content == pdf and headers['Content-Type'] == 'application/pdf', 'An approved customer can download their PDF')
        check(client_a.get('download', id=other_document['id'])[0] == 404, 'Guessing another document ID never returns the PDF')
        check('login' in anonymous.get('download', id=own_document['id'])[3], 'Logged-out users cannot download private documents')
        check((temp / 'private-files' / own_document['storage_key']).is_file(), 'PDF bytes are stored outside the public document root')
        check('order=' not in client_a.get('order', id="' OR 1=1 --")[3] and client_a.get('order', id="' OR 1=1 --")[0] == 404, 'Malformed record IDs do not broaden database access')
        payload = '<script>alert("test")</script>'
        status, body, _, ticket_url = client_a.post('ticket_create', page='support', subject='Cable question', message=payload)
        ticket = database('SELECT * FROM pwg_portal_tickets')[0]
        check(status == 200 and b'&lt;script&gt;' in body and payload.encode() not in body, 'Support requests escape customer text')
        check(client_b.get('ticket', id=ticket['id'])[0] == 404, 'Another customer cannot read the support conversation')
        csrf = re.search(rb'name="csrf" value="([a-f0-9]+)"', admin.get('admin')[1])[1].decode()
        status, body, _, _ = admin.request('/portal/?page=ticket&id=' + ticket['id'], {'csrf': csrf, 'action': 'ticket_reply', 'ticket_id': ticket['id'], 'message': 'PWG reply', 'status': 'waiting_for_customer'})
        check(status == 200 and b'PWG reply' in body and b'Waiting for customer' in body, 'Staff can reply to a support request and update its status')
        check(b'PWG reply' in client_a.get('ticket', id=ticket['id'])[1], 'Customer sees the staff reply in their conversation')
        orders_page = client_a.get('orders')[1]
        check(b'href="/portal/?page=quote-request">Request a quote</a>' in orders_page, 'Orders links to the new quote request form')
        check('login' in anonymous.get('quote-request')[3] and b'Send quote request' not in anonymous.get('quote-request')[1], 'Quote request form requires a customer session')
        invalid = client_a.post('quote_request', page='quote-request', subject='C1 series', details='24 × 250 mm', needed_by='2027-02-30')
        check(b'Enter a valid requested delivery date' in invalid[1] and not database("SELECT id FROM pwg_portal_tickets WHERE subject LIKE 'Quote request:%'"), 'Invalid quote date does not create a request')
        body = client_a.request('/portal/?page=quote-request', {'csrf':'wrong','action':'quote_request','subject':'Quote','details':'24 cables'})[0]
        check(body == 403, 'Quote requests require a valid CSRF token')
        before_orders = database('SELECT id FROM pwg_portal_orders ORDER BY id')
        status, body, _, _ = client_a.post('quote_request', page='quote-request', subject='C1 series quote', details='24 × 250 mm, SMA\n6 × 300 mm, SMA', reference='RFQ-44', needed_by='2027-03-11', customer_id=bob)
        quote = database("SELECT id,customer_id FROM pwg_portal_tickets WHERE subject=?", ['Quote request: C1 series quote'])[0]
        check(status == 200 and b'Quote request sent to PWG' in body and b'This is not an order' in body and b'RFQ-44' in body and quote['customer_id'] == alice, 'Customer submits a multiproduct quote request and sees confirmation')
        check(database('SELECT id FROM pwg_portal_orders ORDER BY id') == before_orders, 'A quote request does not create an order')
        check(b'C1 series quote' in client_a.get('orders')[1] and b'C1 series quote' in admin.get('admin-support')[1], 'Quote appears in customer Orders and in staff Support')
        check(b'C1 series quote' not in client_b.get('orders')[1] and client_b.get('ticket', id=quote['id'])[0] == 404, 'Other customers cannot see the quote request')
        csrf = re.search(rb'name="csrf" value="([a-f0-9]+)"', admin.get('admin-support')[1])[1].decode()
        admin.request('/portal/?page=ticket&id=' + quote['id'], {'csrf': csrf, 'action': 'ticket_reply', 'ticket_id': quote['id'], 'message': 'PWG quote follow-up', 'status': 'waiting_for_customer'})
        check(b'PWG quote follow-up' in client_a.get('ticket', id=quote['id'])[1], 'Staff can reply to the quote from the existing portal conversation')
        history = client_a.get('quote-history')[1]
        check(b'C1 series quote' in history and b'Awaiting quote' in history and b'Valid through' in history and
              b'View all quote requests' in client_a.get('orders')[1], 'Quote requests are filed in a dedicated customer history without inventing a validity date')
        quote_path = '/portal/?page=ticket&id=' + quote['id']
        customer_csrf = re.search(rb'name="csrf" value="([a-f0-9]+)"', client_a.request(quote_path)[1])[1].decode()
        params = {'action':'admin_quote_terms','ticket_id':quote['id'],'quote_number':'PWG-TEST-01','valid_until':'2099-12-25'}
        check(client_a.request(quote_path, {'csrf':customer_csrf, **params})[0] == 403, 'Customers cannot set their own quote validity')
        admin_csrf = re.search(rb'name="csrf" value="([a-f0-9]+)"', admin.request(quote_path)[1])[1].decode()
        invalid_terms = admin.request(quote_path, {'csrf':admin_csrf, **params, 'valid_until':'2099-02-30'})
        check(b'Enter a valid quote expiration date' in invalid_terms[1] and not database('SELECT ticket_id FROM pwg_portal_quote_terms'), 'Invalid quote dates are not published')
        saved = admin.request(quote_path, {'csrf':admin_csrf, **params})
        check(b'Quote validity saved' in saved[1] and b'Dec 25, 2099' in client_a.get('orders')[1]
              and b'PWG-TEST-01' in client_a.get('quote-history')[1] and b'Dec 25, 2099' in client_a.request(quote_path)[1],
              'Admin can publish one validity date that appears in Orders, history and details')
        check(b'PWG-TEST-01' not in client_b.get('quote-history')[1] and client_b.request(quote_path)[0]==404, 'Other customer accounts cannot see the quote validity')
        admin.request(quote_path, {'csrf':admin_csrf, **params, 'valid_until':'2001-12-25'})
        check(b'Expired' in client_a.get('quote-history')[1] and b'Dec 25, 2001' in client_a.get('quote-history')[1]
              and len(database('SELECT ticket_id FROM pwg_portal_quote_terms'))==1, 'A past validity date shows Expired while preserving the original request')
        rfq_payload = [
            {'geometry':'0047', 'length':'250', 'end_a':'SMAM', 'end_b':'NONE', 'inner':'CN10', 'outer':'STD',
             'features':['NM'], 'plating':[{'metal':'PD','thickness':'0.750'},{'metal':'AU','thickness':'0.110'}], 'quantity':'24'},
            {'geometry':'0047E', 'length':'300', 'end_a':'NONE', 'end_b':'NONE', 'inner':'STD', 'outer':'STD',
             'features':[], 'plating':[], 'quantity':'6'},
        ]
        rfq_values = {'subject':'Two cable builds','company':'Test lab','contact':'Sample Customer',
                      'items':json.dumps(rfq_payload),'notes':'RFQ in EUR','needed_by':'2027-04-01'}
        outbox = temp / 'rfq-mail.jsonl'
        def mail_out():
            return [json.loads(line) for line in outbox.read_text().splitlines()] if outbox.exists() else []

        body = anonymous.get('quote-configurator')[1]
        check(b'Configure a C1 cable' in body and b'Connector A' in body and b'Connector B' in body and b'None / unterminated' in body, 'The public catalog configurator offers independent connector choices')
        account_form = client_a.get('quote-request')[1]
        check(b'Configure a C1 cable' in account_form and b'value="alice@example.test" readonly' in account_form
              and b'value="Alice" readonly' in account_form, 'The Orders builder automatically uses read-only portal identity')
        completed = client_a.post('rfq_submit', page='quote-request', email='alice@example.test', **rfq_values)
        check(b'Quote request received' in completed[1] and b'PWG-C1-0047-MIXED-0250' in completed[1]
              and b'PWG-C1-0047E-RAW-0300' in completed[1] and b'Palladium' in completed[1],
              'Approved customer submits mixed and unterminated cables together with no extra verification')
        check(len(mail_out())==1 and mail_out()[0]['to']=='info@pwgquantum.com' and '\t24\t' in mail_out()[0]['body']
              and '\t6\t' in mail_out()[0]['body'], 'PWG receives both quantities in one RFQ email')
        invalid_rows = json.loads(json.dumps(rfq_payload)); invalid_rows[0]['end_a']='unlisted'
        invalid = anonymous.post('rfq_submit', page='quote-configurator', email='guest@example.test', **{**rfq_values,'items':json.dumps(invalid_rows)})
        check(b'Select the cable materials and connectors' in invalid[1] and len(mail_out())==1, 'Invalid connector choices cannot send mail')
        pending = anonymous.post('rfq_submit', page='quote-configurator', email='guest@example.test', **{**rfq_values,'subject':'Guest two-item quote'})
        check(b'Check your email' in pending[1] and len(mail_out())==2 and mail_out()[1]['to']=='guest@example.test'
              and b'Guest two-item quote' not in admin.get('admin-rfq')[1], 'Guest receives verification only; pending requests are invisible to staff')
        token = re.search(r'token=([a-f0-9]{64})', mail_out()[1]['body'])[1]
        check(database('SELECT token_hash FROM pwg_portal_rfq WHERE email=?', ['guest@example.test'])[0]['token_hash'] == hashlib.sha256(token.encode()).hexdigest(), 'Verification token is stored only as a hash')
        new_browser = Client(origin)
        check(b'Verify email and send request' in new_browser.get('quote-verify',token=token)[1] and len(mail_out())==2, 'Opening the email link alone does not submit the quote')
        verify_path = '/portal/?page=quote-verify&token=' + token
        csrf = re.search(rb'name="csrf" value="([a-f0-9]+)"', new_browser.request(verify_path)[1])[1].decode()
        confirmed = new_browser.request(verify_path, {'csrf':csrf, 'action':'rfq_confirm', 'token':token})
        check(b'Quote request received' in confirmed[1] and len(mail_out())==3 and 'guest@example.test' in mail_out()[2]['body']
              and b'Guest two-item quote' in admin.get('admin-rfq')[1], 'Guest confirmation sends a single team email and adds a durable staff record')
        check(b'already used' in new_browser.request(verify_path, {'csrf':csrf, 'action':'rfq_confirm', 'token':token})[1]
              and len(mail_out())==3, 'A confirmation cannot deliver the RFQ twice')
        check('admin-login' in anonymous.get('admin-rfq')[3] and b'Guest two-item quote' not in client_a.get('orders')[1],
              'A public verification does not open an account or attach to a different customer')
        alternate = client_a.post('rfq_submit', page='quote-request', email='alternate@example.test', **rfq_values)
        check(b'Quote request received' in alternate[1] and mail_out()[-1]['to']=='info@pwgquantum.com'
              and 'Email: alice@example.test' in mail_out()[-1]['body'] and 'Customer: Alice' in mail_out()[-1]['body']
              and 'alternate@example.test' not in mail_out()[-1]['body'], 'The server ignores submitted identity overrides for approved signed-in customers')
        admin.post('admin_customer', page='admin', customer_id=alice, status='suspended')
        check('login' in client_a.get('documents')[3], 'Suspension immediately revokes an existing customer session')
        admin.post('admin_customer', page='admin', customer_id=alice, status='approved')
        status, body, _, _ = admin.post('admin_reset', page='admin', customer_id=alice)
        match = re.search(rb'page=reset&amp;token=([a-f0-9]{64})', body)
        check(status == 200 and match is not None, 'Staff can generate a one-time password recovery link')
        token = match[1].decode()
        check(database('SELECT token_hash FROM pwg_portal_resets')[0]['token_hash'] == hashlib.sha256(token.encode()).hexdigest(), 'Recovery tokens are hashed in the database')
        new_password = secrets.token_urlsafe(24)
        status, body, _, _ = anonymous.post('reset_password', page='reset', token=token, password=new_password, password_confirm=new_password)
        check(status == 200 and b'Password updated' in body, 'A valid recovery link resets the password')
        status, body, _, _ = anonymous.post('reset_password', page='reset', token=token, password=new_password, password_confirm=new_password)
        check(b'invalid or expired' in body, 'A recovery token cannot be reused')
        check('dashboard' in client_a.post('login', email='alice@example.test', password=new_password)[3], 'The recovered customer can sign in with the new password')
        status, body, _, _ = client_a.post('change_password', page='account', current_password=new_password, password=customer_password, password_confirm=customer_password)
        check(status == 200 and b'Password updated' in body, 'A customer can change their own password')
        check(database('SELECT serial_number FROM pwg_cables ORDER BY serial_number') == [{'serial_number': 'TEST-A'}, {'serial_number': 'TEST-B'}, {'serial_number': 'TEST-C'}], 'Portal workflows preserve existing cable records')
        check(len(database('SELECT * FROM pwg_portal_audit')) >= 8, 'Privileged account and sharing changes create an audit record')
        for _ in range(13):
            status, _, _, _ = anonymous.post('login', email='rate@example.test', password='wrong-password')
            if status == 429:
                break
        check(status == 429, 'Repeated sign-in attempts are rate limited')
        # A cable-specific database failure must not cut off the rest of either page.
        database('ALTER TABLE pwg_cables RENAME TO pwg_cables_unavailable')
        status, body, _, _ = client_a.get('dashboard')
        check(status == 200 and b'Cable records are temporarily unavailable' in body and b'Recent orders' in body and b'ORDER-A' in body, 'Dashboard still renders the rest of the page if cable records fail')
        status, body, _, _ = client_a.get('cables')
        check(status == 200 and b'Cable records are temporarily unavailable' in body and b'Register a Cable' in body, 'Cable requests remain available when the assigned list fails')
        database('ALTER TABLE pwg_cables_unavailable RENAME TO pwg_cables')
        server_log.flush()
        errors = (temp / 'server.log').read_text(errors='replace')
        check('Fatal error' not in errors and 'Uncaught' not in errors, 'HTTP scenarios finish without uncaught PHP errors')
        print(f'Customer portal: {checks} integration checks passed ({"MySQL" if mysql else "SQLite"}).', flush=True)
    except Exception:
        server_log.flush()
        log_text = (temp / 'server.log').read_text(errors='replace')
        important = [line for line in log_text.splitlines() if any(word in line for word in ['Warning', 'Fatal', 'PWG portal', 'Uncaught'])]
        print('\n'.join(important[-15:]) if important else log_text[-1500:], flush=True)
        raise
    finally:
        server.terminate()
        server.wait(timeout=10)
        server_log.close()
