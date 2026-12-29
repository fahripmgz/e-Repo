#!/usr/bin/env python3
"""
Uji otomatis seluruh modul API e-Repo (fungsional + keamanan).

Hanya memakai library bawaan Python 3 (tanpa pip install).

    BASE_URL=http://localhost:8765 ADMIN_USER=superadmin ADMIN_PASS='...' python3 tests/api_test.py

Skrip membuat department & user uji berawalan "T<acak>", lalu menghapusnya kembali di akhir.
Catatan: setiap kali dijalankan ada ±7 percobaan login gagal (uji brute force). Jalankan maksimal
2x dalam 15 menit dari IP yang sama, karena di atas 20 kegagalan per IP login dikunci sementara.
"""
import http.cookiejar
import io
import json
import os
import random
import string
import sys
import time
import urllib.error
import urllib.request
import uuid

BASE = os.environ.get('BASE_URL', 'http://localhost:8080').rstrip('/')
ADMIN_USER = os.environ.get('ADMIN_USER', 'superadmin')
ADMIN_PASS = os.environ.get('ADMIN_PASS', '')
RID = ''.join(random.choices(string.ascii_uppercase, k=5))
PASSWORD = 'Uji-' + uuid.uuid4().hex[:12]

results = []  # (grup, nama, status, detail)
# Jeda antar-request agar tidak terkena rate limit nginx (30 req/detik per IP).
MIN_INTERVAL = float(os.environ.get('MIN_INTERVAL', '0.05'))
_last_request = [0.0]
current_group = ['-']

PDF = b'%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n'


# ---------------------------------------------------------------------------- klien HTTP

class Resp:
    def __init__(self, status, headers, body):
        self.status = status
        self.headers = {k.lower(): v for k, v in headers.items()}
        self.body = body

    @property
    def json(self):
        try:
            return json.loads(self.body.decode('utf-8'))
        except Exception:
            return None


class Client:
    def __init__(self, name=''):
        self.name = name
        self.jar = http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.jar),
            NoRedirect(),
        )
        self.csrf = None

    def request(self, method, path, body=None, headers=None, raw=None, csrf=True):
        wait = MIN_INTERVAL - (time.time() - _last_request[0])
        if wait > 0:
            time.sleep(wait)
        _last_request[0] = time.time()
        url = BASE + path
        hdrs = {'Accept': 'application/json'}
        data = None
        if raw is not None:
            data, ctype = raw
            hdrs['Content-Type'] = ctype
        elif body is not None:
            data = json.dumps(body).encode()
            hdrs['Content-Type'] = 'application/json'
        if csrf and self.csrf and method not in ('GET', 'HEAD'):
            hdrs['X-CSRF-Token'] = self.csrf
        hdrs.update(headers or {})
        req = urllib.request.Request(url, data=data, method=method, headers=hdrs)
        try:
            with self.opener.open(req, timeout=60) as r:
                return Resp(r.status, dict(r.headers), r.read())
        except urllib.error.HTTPError as e:
            return Resp(e.code, dict(e.headers), e.read())

    def get(self, path, **kw):
        return self.request('GET', path, **kw)

    def post(self, path, body=None, **kw):
        return self.request('POST', path, body, **kw)

    def put(self, path, body=None, **kw):
        return self.request('PUT', path, body, **kw)

    def delete(self, path, **kw):
        return self.request('DELETE', path, **kw)

    def login(self, username, password):
        r = self.post('/api/auth/login', {'username': username, 'password': password}, csrf=False)
        if r.status == 200:
            self.csrf = r.json['csrf_token']
        return r

    def upload(self, filename, content, fields=None):
        body, ctype = multipart(fields or {}, {'file': (filename, content)})
        return self.post('/api/documents', raw=(body, ctype))

    def cookie(self, name):
        for c in self.jar:
            if c.name == name:
                return c
        return None


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


def multipart(fields, files):
    boundary = '----erepo' + uuid.uuid4().hex
    out = io.BytesIO()
    for k, v in fields.items():
        out.write(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode())
    for k, (fname, content) in files.items():
        out.write(f'--{boundary}\r\nContent-Disposition: form-data; name="{k}"; filename="{fname}"\r\n'
                  f'Content-Type: application/octet-stream\r\n\r\n'.encode())
        out.write(content)
        out.write(b'\r\n')
    out.write(f'--{boundary}--\r\n'.encode())
    return out.getvalue(), f'multipart/form-data; boundary={boundary}'


# ---------------------------------------------------------------------------- pencatat

def group(name):
    current_group[0] = name
    print(f'\n== {name}')


def check(name, cond, detail=''):
    status = 'LULUS' if cond else 'GAGAL'
    results.append((current_group[0], name, status, '' if cond else str(detail)[:300]))
    print(f'  [{status}] {name}' + ('' if cond else f'  -> {str(detail)[:300]}'))
    return cond


def skip(name, reason):
    results.append((current_group[0], name, 'LEWAT', reason))
    print(f'  [LEWAT] {name}  ({reason})')


def ids(resp, key='data'):
    data = resp.json or {}
    return [x['id'] for x in data.get(key, [])]


# ---------------------------------------------------------------------------- skenario

def main():
    if not ADMIN_PASS:
        print('Set ADMIN_PASS (password super admin) sebelum menjalankan.')
        sys.exit(2)

    admin = Client('admin')
    r = admin.login(ADMIN_USER, ADMIN_PASS)
    if r.status != 200:
        print('Login super admin gagal:', r.status, r.body[:200])
        sys.exit(2)

    created = {'users': [], 'depts': [], 'docs': [], 'clients': {}}
    try:
        run(admin, created)
    except Exception as e:  # pragma: no cover
        import traceback
        traceback.print_exc()
        check('Rangkaian uji berjalan sampai selesai', False, repr(e))
    finally:
        cleanup(admin, created)
        report()


def run(admin, created):
    # ------------------------------------------------------------ persiapan data uji
    group('Persiapan')
    da = admin.post('/api/departments', {'code': f'T{RID}A', 'name': f'Uji {RID} A', 'max_upload_mb': 1})
    db_ = admin.post('/api/departments', {'code': f'T{RID}B', 'name': f'Uji {RID} B'})
    check('Buat 2 department uji', da.status == 201 and db_.status == 201, (da.status, da.body[:200]))
    dept_a, dept_b = da.json['data']['id'], db_.json['data']['id']
    created['depts'] += [dept_a, dept_b]

    def mkuser(suffix, dept, role='user'):
        u = admin.post('/api/users', {
            'username': f't{RID.lower()}{suffix}', 'name': f'Uji {suffix}', 'email': f't{RID.lower()}{suffix}@example.com',
            'password': PASSWORD, 'role': role, 'department_id': dept,
        })
        check(f'Buat user {suffix} ({role})', u.status == 201, u.body[:200])
        created['users'].append(u.json['data']['id'])
        c = Client(suffix)
        lr = c.login(f't{RID.lower()}{suffix}', PASSWORD)
        check(f'Login user {suffix}', lr.status == 200, lr.body[:200])
        return u.json['data'], c

    adm_a, c_adm_a = mkuser('adma', dept_a, 'dept_admin')
    ua1, c_a1 = mkuser('a1', dept_a)
    ua2, c_a2 = mkuser('a2', dept_a)
    ub1, c_b1 = mkuser('b1', dept_b)

    # ------------------------------------------------------------ autentikasi & sesi
    group('Autentikasi & sesi')
    anon = Client('anon')
    check('Tanpa login: /api/documents ditolak 401', anon.get('/api/documents').status == 401)
    check('Password salah ditolak 401', Client().login(ua1['username'], 'salah-password').status == 401)
    me = c_a1.get('/api/auth/me').json
    check('/auth/me mengembalikan user & token CSRF', me and me['user']['id'] == ua1['id'] and me['csrf_token'])
    sid = c_a1.cookie('NYTREPO_SID')
    check('Cookie sesi HttpOnly', sid is not None and sid.has_nonstandard_attr('HttpOnly'), sid and sid._rest)
    check('Cookie sesi SameSite=Strict', sid is not None and str(sid._rest.get('SameSite', '')).lower() == 'strict', sid and sid._rest)
    r = c_a1.post('/api/folders', {'space': 'department', 'name': 'x'}, csrf=False)
    check('Request tanpa token CSRF ditolak 419', r.status == 419, r.status)
    r = c_a1.post('/api/folders', {'space': 'department', 'name': 'x'}, headers={'X-CSRF-Token': 'palsu'}, csrf=False)
    check('Token CSRF palsu ditolak 419', r.status == 419, r.status)
    fake_user = f'tidakada{RID.lower()}'
    codes = [Client().login(fake_user, 'x').status for _ in range(6)]
    # Bisa terkunci lebih awal oleh rate limit nginx (10 login/menit per IP) — itu juga benar.
    check('Brute force: paling lambat percobaan ke-6 dikunci 429', codes[0] == 401 and codes[5] == 429 and set(codes) <= {401, 429}, codes)
    st1 = c_a1.get('/api/auth/session', headers={'X-Passive': '1'}).json
    check('Status sesi tersedia (sisa waktu & batas)', st1 and st1['idle_left'] > 0 and st1['absolute_left'] > 0, st1)
    time.sleep(2.2)
    c_a1.get('/api/notifications/unread-count', headers={'X-Passive': '1'})
    st2 = c_a1.get('/api/auth/session', headers={'X-Passive': '1'}).json
    check('Request otomatis (pasif) tidak memperpanjang sesi', st2['idle_left'] <= st1['idle_left'] - 2, (st1, st2))
    st3 = c_a1.post('/api/auth/keepalive').json
    check('"Tetap masuk" memperpanjang sesi', st3['idle_left'] >= st2['idle_left'] + 2, (st2, st3))
    tmp = Client()
    tmp.login(ua2['username'], PASSWORD)
    tmp.post('/api/auth/logout')
    check('Setelah logout sesi tidak berlaku', tmp.get('/api/documents').status == 401)

    # ------------------------------------------------------------ hak akses role
    group('Hak akses administrasi')
    check('User biasa tidak bisa buka /api/users (403)', c_a1.get('/api/users').status == 403)
    check('User biasa tidak bisa buka /api/settings (403)', c_a1.get('/api/settings').status == 403)
    check('User biasa tidak bisa buka /api/departments (403)', c_a1.get('/api/departments').status == 403)
    check('Admin dept tidak bisa buka /api/settings (403)', c_adm_a.get('/api/settings').status == 403)
    r = c_adm_a.post('/api/users', {'username': f't{RID.lower()}esc', 'name': 'Eskalasi', 'password': PASSWORD,
                                     'role': 'super_admin', 'department_id': dept_b})
    ok = r.status == 201 and r.json['data']['role'] == 'user' and r.json['data']['department']['id'] == dept_a
    check('Admin dept tidak bisa membuat super admin / user di dept lain', ok, r.body[:200])
    if r.status == 201:
        created['users'].append(r.json['data']['id'])
    users_seen = {u['department']['id'] for u in c_adm_a.get('/api/users').json['data']}
    check('Admin dept hanya melihat user department-nya', users_seen == {dept_a}, users_seen)
    r = c_adm_a.put(f'/api/users/{ub1["id"]}', {'username': ub1['username'], 'name': 'hack', 'role': 'user'})
    check('Admin dept tidak bisa mengubah user dept lain (404)', r.status == 404, r.status)
    me_admin = admin.get('/api/auth/me').json['user']
    r = admin.put(f'/api/users/{me_admin["id"]}', {'username': me_admin['username'], 'name': me_admin['name'],
                                                   'role': 'user', 'department_id': me_admin['department']['id']})
    check('Super admin tidak bisa menurunkan role sendiri (409)', r.status == 409, r.status)

    # ------------------------------------------------------------ upload & validasi
    group('Upload & validasi file')
    r = c_a1.upload('virus.exe', b'MZ\x90\x00')
    check('Ekstensi .exe ditolak 422', r.status == 422, r.status)
    r = c_a1.upload('palsu.pdf', b'<?php system($_GET["c"]); ?>')
    check('File PHP berkedok .pdf ditolak 422', r.status == 422, r.status)
    r = c_a1.upload('besar.pdf', PDF + b'0' * (1024 * 1024 + 10))
    check('Melebihi batas department (1 MB) ditolak 413', r.status == 413, r.status)
    r = c_a1.upload('../../../etc/passwd.pdf', PDF, {'title': '<script>alert(1)</script>', 'visibility': 'private'})
    ok = r.status == 201 and '/' not in r.json['data']['original_name'] and '..' not in r.json['data']['original_name'].replace('passwd.pdf', '')
    check('Nama file path traversal dibersihkan', ok, r.body[:200])
    if r.status == 201:
        created['docs'].append(r.json['data']['id'])
        check('Judul berisi HTML disimpan apa adanya (di-escape oleh tampilan)',
              r.json['data']['title'] == '<script>alert(1)</script>' and r.headers.get('content-type', '').startswith('application/json'))
    r = c_a1.upload('kosong.pdf', b'')
    check('File kosong ditolak', r.status in (413, 422), r.status)
    r = c_a1.upload('ok.pdf', PDF, {'visibility': 'shared', 'shares': '[]'})
    check('Visibilitas "dibagikan" tanpa target ditolak 422', r.status == 422, r.status)
    r = c_a1.upload('ok.pdf', PDF, {'visibility': 'rahasia'})
    check('Visibilitas tidak dikenal ditolak 422', r.status == 422, r.status)

    # ------------------------------------------------------------ matriks hak akses dokumen
    group('Hak akses dokumen')

    def up(title, fields):
        rr = c_a1.upload(f'{title}.pdf', PDF, dict({'title': title}, **fields))
        check(f'Upload "{title}"', rr.status == 201, rr.body[:200])
        created['docs'].append(rr.json['data']['id'])
        return rr.json['data']['id']

    d_priv = up('Privat', {'visibility': 'private'})
    d_dept = up('Departemen', {'visibility': 'department', 'allow_download': '0'})
    d_share = up('Dibagikan', {'visibility': 'shared', 'notify': '0',
                               'shares': json.dumps([{'type': 'user', 'id': ub1['id'], 'permission': 'view'}])})
    d_pub = up('Publik', {'visibility': 'public'})

    def can_get(c, d):
        return c.get(f'/api/documents/{d}').status == 200

    check('Pemilik bisa membuka dokumen privat', can_get(c_a1, d_priv))
    check('Rekan satu dept TIDAK bisa membuka dokumen privat (404)', c_a2.get(f'/api/documents/{d_priv}').status == 404)
    check('Admin dept bisa membuka dokumen privat anggotanya', can_get(c_adm_a, d_priv))
    check('User dept lain TIDAK bisa membuka dokumen privat (404)', c_b1.get(f'/api/documents/{d_priv}').status == 404)
    check('Rekan satu dept bisa membuka dokumen "department"', can_get(c_a2, d_dept))
    check('User dept lain TIDAK bisa membuka dokumen "department"', not can_get(c_b1, d_dept))
    check('Dokumen "department" tanpa izin unduh: unduh ditolak 403', c_a2.get(f'/api/documents/{d_dept}/download').status == 403)
    check('Dokumen "department" tanpa izin unduh: preview boleh', c_a2.get(f'/api/documents/{d_dept}/preview').status == 200)
    check('Penerima share bisa membuka dokumen', can_get(c_b1, d_share))
    check('Share "hanya lihat": unduh ditolak 403', c_b1.get(f'/api/documents/{d_share}/download').status == 403)
    check('Bukan penerima share tidak bisa membuka (404)', c_a2.get(f'/api/documents/{d_share}').status == 404)
    check('Dokumen publik bisa dibuka user dept lain', can_get(c_b1, d_pub))
    dl = c_b1.get(f'/api/documents/{d_pub}/download')
    check('Unduh dokumen publik berhasil & isi file utuh', dl.status == 200 and dl.body == PDF, dl.status)
    check('Unduhan memakai Content-Disposition attachment', 'attachment' in dl.headers.get('content-disposition', ''))
    check('Unduhan memakai X-Content-Type-Options: nosniff', dl.headers.get('x-content-type-options') == 'nosniff')
    check('IDOR: user lain tidak bisa mengubah dokumen (403/404)',
          c_b1.put(f'/api/documents/{d_pub}', {'title': 'hack', 'visibility': 'public'}).status in (403, 404))
    check('IDOR: user lain tidak bisa menghapus dokumen (403/404)', c_b1.delete(f'/api/documents/{d_pub}').status in (403, 404))
    check('IDOR: user lain tidak bisa ganti judul dokumen', c_a2.put(f'/api/documents/{d_dept}/rename', {'title': 'x'}).status in (403, 404))
    listed_b = ids(c_b1.get('/api/documents?scope=accessible&per_page=100'))
    check('Daftar dokumen user B hanya berisi yang berhak', d_priv not in listed_b and d_dept not in listed_b and d_share in listed_b and d_pub in listed_b, listed_b)
    check('Tab "Dibagikan ke Saya" berisi dokumen share', d_share in ids(c_b1.get('/api/documents?scope=shared')))

    # ------------------------------------------------------------ SQL injection & input aneh
    group('Injeksi & input tidak valid')
    r = c_b1.get('/api/documents?scope=accessible&q=' + urllib.request.quote("' OR '1'='1' -- "))
    check("Pencarian dengan payload SQL injection aman (200, tidak bocor)", r.status == 200 and d_priv not in ids(r), r.status)
    r = c_b1.get('/api/documents?q=' + urllib.request.quote('%') + '&per_page=100')
    check("Karakter wildcard '%' diperlakukan sebagai teks", r.status == 200 and d_priv not in ids(r))
    check('Scope tidak dikenal ditolak 422', c_b1.get('/api/documents?scope=semua%27').status == 422)
    check('ID non-angka tidak cocok route (404)', c_b1.get('/api/documents/1%20OR%201=1').status == 404)
    check('per_page raksasa dibatasi', c_b1.get('/api/documents?per_page=99999').json['meta']['per_page'] <= 100)
    r = c_b1.post('/api/folders', raw=(b'{rusak', 'application/json'))
    check('JSON rusak ditolak 400', r.status == 400, r.status)

    # ------------------------------------------------------------ folder
    group('Folder')
    f1 = c_a1.post('/api/folders', {'space': 'department', 'name': f'Folder {RID}'})
    check('Buat folder department', f1.status == 201, f1.body[:200])
    f1 = f1.json['data']['id']
    f1b = c_a1.post('/api/folders', {'space': 'department', 'name': f'Folder {RID}'}).json['data']
    check('Nama folder kembar otomatis diberi (2)', f1b['name'] == f'Folder {RID} (2)', f1b['name'])
    sub = c_a1.post('/api/folders', {'space': 'department', 'name': 'Sub', 'parent_id': f1}).json['data']['id']
    check('User dept lain tidak bisa membuka folder (404)', c_b1.get(f'/api/explorer?space=department&folder_id={f1}').status == 404)
    check('User dept lain tidak bisa membuat folder di dept lain (403)',
          c_b1.post('/api/folders', {'space': 'department', 'department_id': dept_a, 'name': 'x'}).status == 403)
    check('Rekan bukan pembuat tidak bisa ganti nama folder (403)', c_a2.put(f'/api/folders/{f1}', {'name': 'x'}).status == 403)
    check('Admin dept bisa ganti nama folder anggota', c_adm_a.put(f'/api/folders/{f1b["id"]}', {'name': f'Ganti {RID}'}).status == 200)
    r = c_a1.put(f'/api/folders/{f1}', {'color': 'purple', 'label': 'Penting'})
    check('Atur warna & label folder', r.status == 200 and r.json['data']['color'] == 'purple' and r.json['data']['label'] == 'Penting', r.body[:200])
    check('Warna tidak dikenal ditolak 422', c_a1.put(f'/api/folders/{f1}', {'color': 'pink'}).status == 422)
    check('Label > 30 karakter ditolak 422', c_a1.put(f'/api/folders/{f1}', {'label': 'x' * 31}).status == 422)
    check('Nama folder berisi "/" dibersihkan', c_a1.post('/api/folders', {'space': 'personal', 'name': 'a/b'}).json['data']['name'] == 'ab')
    parent = f1
    depth_err = None
    for i in range(11):
        rr = c_a1.post('/api/folders', {'space': 'department', 'name': f'L{i}', 'parent_id': parent})
        if rr.status != 201:
            depth_err = rr.status
            break
        parent = rr.json['data']['id']
    check('Kedalaman folder dibatasi 10 tingkat (409)', depth_err == 409, depth_err)
    pf = c_b1.post('/api/folders', {'space': 'personal', 'name': 'Pribadi B'}).json['data']['id']
    check('Folder Saya milik orang lain tidak bisa dibuka (404)', c_a1.get(f'/api/explorer?space=personal&folder_id={pf}').status == 404)
    ex = c_a2.get(f'/api/explorer?space=department&folder_id={sub}')
    check('Explorer menampilkan breadcrumb', ex.status == 200 and [b['id'] for b in ex.json['location']['breadcrumbs']] == [f1, sub])

    # ------------------------------------------------------------ clipboard
    group('Salin, pindah, drag & drop')

    def paste(c, mode, items, target):
        return c.post('/api/clipboard/paste', {'mode': mode, 'items': items, 'target': target}).json

    res = paste(c_a1, 'move', [{'type': 'document', 'id': d_dept}], {'space': 'department', 'folder_id': sub})
    check('Pemilik memindahkan dokumen ke folder', res['done'] == 1, res)
    res = paste(c_a2, 'move', [{'type': 'document', 'id': d_dept}], {'space': 'department', 'folder_id': f1})
    check('Rekan tanpa hak kelola tidak bisa memindahkan', res['done'] == 0 and res['skipped'], res)
    res = paste(c_a2, 'copy', [{'type': 'document', 'id': d_dept}], {'space': 'personal'})
    check('Dokumen "hanya lihat" tidak bisa disalin', res['done'] == 0, res)
    res = paste(c_adm_a, 'move', [{'type': 'document', 'id': d_priv}], {'space': 'personal'})
    check('Admin tidak bisa memindah dokumen orang ke Folder Saya-nya', res['done'] == 0, res)
    res = paste(c_a1, 'move', [{'type': 'folder', 'id': f1}], {'space': 'department', 'folder_id': sub})
    check('Folder tidak bisa dipindah ke dalam dirinya sendiri', res['done'] == 0, res)
    res = paste(c_b1, 'copy', [{'type': 'document', 'id': d_priv}], {'space': 'personal'})
    check('Salin dokumen yang tidak boleh dilihat: dilewati tanpa membocorkan judul',
          res['done'] == 0 and res['skipped'][0]['name'] is None, res)
    res = paste(c_a1, 'copy', [{'type': 'folder', 'id': f1}], {'space': 'personal'})
    check('Salin folder beserta isi ke Folder Saya', res['done'] == 1 and res['copied_documents'] >= 1, res)
    res = paste(c_a1, 'move', [{'type': 'folder', 'id': f1}], {'space': 'personal'})
    check('Folder tidak bisa dipindah ke ruang lain (pakai Salin)', res['done'] == 0, res)

    # ------------------------------------------------------------ sampah
    group('Sampah')
    check('Hapus dokumen → masuk Sampah', c_a1.delete(f'/api/documents/{d_pub}').status == 204)
    check('Dokumen di Sampah tidak bisa dibuka (404)', c_b1.get(f'/api/documents/{d_pub}').status == 404)
    check('Dokumen di Sampah tidak tampil di daftar', d_pub not in ids(c_b1.get('/api/documents?per_page=100')))
    trash = c_a1.get('/api/trash').json['data']
    check('Dokumen tampil di Sampah pemilik', any(t['type'] == 'document' and t['id'] == d_pub for t in trash))
    check('User lain tidak melihat Sampah orang lain', not any(t['id'] == d_pub for t in c_b1.get('/api/trash').json['data']))
    check('User lain tidak bisa memulihkan (404)', c_b1.post('/api/trash/restore', {'type': 'document', 'id': d_pub}).status == 404)
    check('Pemilik memulihkan dokumen', c_a1.post('/api/trash/restore', {'type': 'document', 'id': d_pub}).status == 200)
    check('Dokumen kembali bisa dibuka', can_get(c_b1, d_pub))
    tf = c_a1.post('/api/folders', {'space': 'department', 'name': f'Hapus {RID}'}).json['data']['id']
    tdoc = c_a1.upload('dalam.pdf', PDF, {'folder_id': tf, 'visibility': 'department'}).json['data']['id']
    created['docs'].append(tdoc)
    check('Hapus folder berisi dokumen → Sampah', c_a1.delete(f'/api/folders/{tf}').status == 200)
    check('Isi folder ikut tidak terlihat', c_a2.get(f'/api/documents/{tdoc}').status == 404)
    check('Pulihkan folder beserta isi', c_a1.post('/api/trash/restore', {'type': 'folder', 'id': tf}).status == 200
          and can_get(c_a2, tdoc))
    c_a1.delete(f'/api/folders/{tf}')
    check('Hapus permanen folder', c_a1.post('/api/trash/purge', {'type': 'folder', 'id': tf}).status == 200)
    check('Setelah hapus permanen tidak bisa dipulihkan', c_a1.post('/api/trash/restore', {'type': 'folder', 'id': tf}).status == 404)

    # ------------------------------------------------------------ notifikasi
    group('Notifikasi & Inbox')
    c_a1.put(f'/api/documents/{d_share}', {'title': 'Dibagikan', 'visibility': 'shared', 'notify': False,
                                            'shares': [{'type': 'user', 'id': ub1['id'], 'permission': 'view'},
                                                       {'type': 'user', 'id': ua2['id'], 'permission': 'download'}]})
    n = c_a2.get('/api/notifications').json
    check('Penerima share baru mendapat notifikasi', n['unread'] >= 1 and any(x['link'] == f'/documents/{d_share}' for x in n['data']), n)
    before_b = c_b1.get('/api/notifications/unread-count').json['unread']
    check('Penerima lama tidak dikirimi ulang', before_b == 1, before_b)
    check('Tandai semua dibaca', c_a2.post('/api/notifications/read', {'all': True}).json['unread'] == 0)
    c_adm_a.delete(f'/api/documents/{d_dept}')
    check('Pemilik diberi tahu saat dokumennya dihapus admin',
          any(x['type'] == 'trash' for x in c_a1.get('/api/notifications?filter=unread').json['data']))
    c_a1.post('/api/trash/restore', {'type': 'document', 'id': d_dept})
    nid = c_a2.get('/api/notifications').json['data'][0]['id']
    check('User lain tidak bisa menghapus notifikasi orang lain', c_b1.delete(f'/api/notifications/{nid}').status == 200
          and any(x['id'] == nid for x in c_a2.get('/api/notifications').json['data']))

    # ------------------------------------------------------------ email
    group('Email')
    settings = admin.get('/api/settings').json['data']
    check('Password SMTP tidak pernah dikirim ke browser', 'password' not in settings['mail_config'])
    r = admin.put('/api/settings/mail', {'mode': 'custom', 'host': 'bad host!', 'port': 99999, 'encryption': 'x',
                                         'from_address': 'bukan-email', 'max_attachment_mb': 0, 'app_url': 'ftp://x'})
    check('Pengaturan email tidak valid ditolak 422 (5 field)', r.status == 422 and len(r.json['errors']) >= 5, r.body[:300])
    check('Admin dept tidak bisa mengubah pengaturan email', c_adm_a.put('/api/settings/mail', {'mode': 'env'}).status == 403)
    if settings['mail']['enabled']:
        r = c_a1.post(f'/api/documents/{d_priv}/email', {'emails': ['bukan email']})
        check('Kirim email ke alamat tidak valid ditolak 422', r.status == 422)
        r = c_a1.post(f'/api/documents/{d_priv}/email', {'emails': [f'x{i}@example.com' for i in range(11)]})
        check('Lebih dari 10 penerima ditolak 422', r.status == 422)
        r = c_b1.post(f'/api/documents/{d_share}/email', {'emails': ['x@example.com']})
        check('Dokumen "hanya lihat" tidak bisa dikirim lewat email (403)', r.status == 403, r.status)
        r = c_a1.post(f'/api/documents/{d_priv}/email', {'emails': [ua2['email']], 'message': 'uji'})
        check('Kirim dokumen sebagai lampiran email', r.status == 200, r.body[:200])
    else:
        skip('Kirim dokumen lewat email', 'email belum aktif di server')

    # ------------------------------------------------------------ permintaan dokumen
    group('Permintaan dokumen')
    r = c_b1.post('/api/requests', {'kind': 'new', 'target_type': 'department', 'target_id': dept_a,
                                    'title': f'Laporan {RID}', 'message': 'Mohon kirim', 'permission': 'download'})
    check('Minta dokumen baru ke department', r.status == 201, r.body[:200])
    req_new = r.json['data']['id'] if r.status == 201 else 0
    r = c_b1.post('/api/requests', {'kind': 'new', 'target_type': 'user', 'target_id': ub1['id'], 'title': 'Diri sendiri'})
    check('Tidak bisa meminta ke diri sendiri (422)', r.status == 422, r.status)
    r = c_b1.post('/api/requests', {'kind': 'new', 'target_type': 'user', 'target_id': ua1['id'], 'title': 'x', 'due_date': '2000-01-01'})
    check('Judul terlalu pendek & tanggal lampau ditolak (422)', r.status == 422 and len(r.json['errors']) >= 2, r.body[:200])
    inc_a2 = c_a2.get('/api/requests?box=incoming').json['data']
    check('Semua anggota department tujuan melihat permintaan', any(x['id'] == req_new and x['can_handle'] for x in inc_a2))
    check('Anggota department tujuan diberi notifikasi',
          any(x['type'] == 'request' for x in c_a2.get('/api/notifications').json['data']))
    check('User department lain tidak melihat permintaan', c_b1.get('/api/requests?box=incoming').json['data'] == [])
    check('Peminta melihatnya di "Permintaan saya"', any(x['id'] == req_new for x in c_b1.get('/api/requests?box=outgoing').json['data']))
    check('Ringkasan jumlah permintaan masuk', c_a2.get('/api/requests/summary', headers={'X-Passive': '1'}).json['incoming_open'] >= 1)
    r = c_a2.post(f'/api/requests/{req_new}/fulfill', {'document_id': d_dept})
    check('Tidak bisa memberikan dokumen milik orang lain (403)', r.status == 403, r.status)
    check('Peminta belum bisa melihat dokumen privat', not can_get(c_b1, d_priv))
    r = c_a1.post(f'/api/requests/{req_new}/fulfill', {'document_id': d_priv, 'permission': 'download', 'note': 'Ini dia'})
    check('Penuhi permintaan dengan dokumen sendiri', r.status == 200 and r.json['data']['status'] == 'fulfilled', r.body[:200])
    check('Peminta kini bisa melihat & mengunduh', can_get(c_b1, d_priv) and c_b1.get(f'/api/documents/{d_priv}').json['data']['permissions']['download'])
    check('Dokumen muncul di "Dibagikan ke saya" peminta',
          any(x['id'] == d_priv for x in c_b1.get('/api/documents?scope=shared').json['data']))
    check('Peminta diberi notifikasi',
          any(x['type'] == 'request_done' for x in c_b1.get('/api/notifications').json['data']))
    check('Permintaan yang sudah dipenuhi tidak bisa diproses lagi (409)',
          c_a2.post(f'/api/requests/{req_new}/reject', {}).status == 409)
    grants = c_a1.get(f'/api/documents/{d_priv}').json['data'].get('grants', [])
    check('Pemilik melihat daftar akses dari permintaan', any(g['user_id'] == ub1['id'] for g in grants), grants)
    check('Penerima tidak bisa mencabut akses (403)', c_b1.delete(f'/api/documents/{d_priv}/grants/{ub1["id"]}').status == 403)
    r = c_a1.delete(f'/api/documents/{d_priv}/grants/{ub1["id"]}')
    check('Pemilik mencabut akses', r.status == 200 and not can_get(c_b1, d_priv), r.status)

    # Minta izin unduh untuk dokumen "hanya lihat"
    r = c_b1.post('/api/requests', {'kind': 'access', 'document_id': d_share})
    check('Minta izin unduh dokumen "hanya lihat"', r.status == 201 and r.json['data']['target']['id'] == ua1['id'], r.body[:200])
    req_acc = r.json['data']['id'] if r.status == 201 else 0
    check('Permintaan akses ganda ditolak (409)', c_b1.post('/api/requests', {'kind': 'access', 'document_id': d_share}).status == 409)
    check('Detail dokumen menandai permintaan tertunda', c_b1.get(f'/api/documents/{d_share}').json['data'].get('pending_access_request') is True)
    check('Minta akses dokumen yang tidak terlihat → 404', c_b1.post('/api/requests', {'kind': 'access', 'document_id': d_priv}).status == 404)
    check('Minta akses padahal sudah bisa unduh → 409', c_a2.post('/api/requests', {'kind': 'access', 'document_id': d_pub}).status in (404, 409))
    check('User lain tidak bisa memproses permintaan orang (404)', c_a2.post(f'/api/requests/{req_acc}/fulfill', {}).status == 404)
    r = c_a1.post(f'/api/requests/{req_acc}/reject', {'note': 'Belum final'})
    check('Pemilik menolak permintaan', r.status == 200 and r.json['data']['status'] == 'rejected', r.body[:200])
    check('Peminta diberi tahu penolakan', any(x['type'] == 'request_rejected' for x in c_b1.get('/api/notifications').json['data']))
    r = c_b1.post('/api/requests', {'kind': 'access', 'document_id': d_share})
    req_acc2 = r.json['data']['id'] if r.status == 201 else 0
    r = c_a1.post(f'/api/requests/{req_acc2}/fulfill', {'permission': 'download'})
    check('Setelah dipenuhi, penerima bisa mengunduh', r.status == 200 and c_b1.get(f'/api/documents/{d_share}/download').status == 200, r.body[:200])
    r = c_b1.post('/api/requests', {'kind': 'new', 'target_type': 'user', 'target_id': ua2['id'], 'title': f'Batal {RID}'})
    rid_c = r.json['data']['id'] if r.status == 201 else 0
    check('Orang lain tidak bisa membatalkan (404)', c_a2.post(f'/api/requests/{rid_c}/cancel').status == 404)
    check('Peminta membatalkan permintaan', c_b1.post(f'/api/requests/{rid_c}/cancel').json['data']['status'] == 'cancelled')

    # ------------------------------------------------------------ antivirus
    group('Antivirus')
    av = admin.get('/api/admin/antivirus')
    check('Status antivirus hanya untuk super admin', c_a1.get('/api/admin/antivirus').status == 403)
    if av.status != 200 or not av.json['data']['installed']:
        skip('Uji antivirus', 'ClamAV tidak terpasang di server ini (CLAMAV_HOST kosong)')
    else:
        avd = av.json['data']
        check('Pemindai terhubung', avd['reachable'], avd.get('error'))
        check('Halaman upload diberi tahu antivirus aktif (tahap "Memindai virus…")',
              c_a1.get('/api/upload-rules').json['data'].get('antivirus') is True)
        r = admin.post('/api/admin/antivirus/test')
        check('Uji pemindai: EICAR terdeteksi, teks biasa bersih', r.status == 200 and r.json['ok'], r.body[:200])
        check('Validasi jadwal scan ulang (0 hari ditolak)',
              admin.put('/api/admin/antivirus', {'enabled': True, 'on_error': 'reject', 'rescan_days': 0}).status == 422)
        # File uji EICAR disusun saat runtime supaya file tes ini sendiri tidak dianggap virus.
        eicar = ('X5O!P%@AP[4\\PZX54(P^)7CC)7}$' + 'EICAR-STANDARD-ANTIVIRUS-' + 'TEST-FILE!$H+H*').encode()
        r = c_a1.upload(f'eicar-{RID}.txt', eicar, {'visibility': 'private'})
        check('Upload berisi virus ditolak (422)', r.status == 422 and b'virus' in r.body.lower(), r.body[:200])
        if r.status == 201:
            created['docs'].append(r.json['data']['id'])
        import io, zipfile
        buf = io.BytesIO()
        with zipfile.ZipFile(buf, 'w') as z:
            # Dokumen Word (.docx) adalah arsip ZIP: virus bisa disisipkan di dalamnya.
            z.writestr('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>')
            z.writestr('word/document.xml', '<w:document/>')
            z.writestr('word/embeddings/lampiran.bin', eicar)
        r = c_a1.upload(f'laporan-{RID}.docx', buf.getvalue(), {'visibility': 'private'})
        check('Virus yang disisipkan di dalam dokumen Word (.docx) ikut terdeteksi', r.status == 422 and b'virus' in r.body.lower(), r.body[:200])
        avd = admin.get('/api/admin/antivirus').json['data']
        check('Upload yang diblokir tercatat di riwayat',
              any(e['kind'] == 'upload_blocked' and RID in e['file_name'] for e in avd['events']))
        check('Super admin diberi notifikasi virus',
              any(n['type'] == 'virus' for n in admin.get('/api/notifications').json['data']))
        r = c_a1.upload(f'bersih-{RID}.pdf', PDF, {'visibility': 'private'})
        check('File bersih lolos dan berstatus "clean"', r.status == 201 and r.json['data']['scan']['status'] == 'clean', r.body[:200])
        if r.status == 201:
            created['docs'].append(r.json['data']['id'])

        scan_cmd = os.environ.get('AV_SCAN_CMD')
        if not scan_cmd:
            skip('Karantina lewat scan ulang', 'set AV_SCAN_CMD untuk menjalankan bin/av-scan.php dari tes')
        else:
            import subprocess
            # Simulasi: dokumen terinfeksi yang sudah tersimpan sebelum antivirus aktif.
            admin.put('/api/admin/antivirus', {'enabled': False, 'on_error': 'reject', 'rescan_days': 7})
            r = c_a1.upload(f'lama-{RID}.txt', eicar, {'visibility': 'department'})
            admin.put('/api/admin/antivirus', {'enabled': True, 'on_error': 'reject', 'rescan_days': 7})
            qid = r.json['data']['id'] if r.status == 201 else 0
            created['docs'].append(qid)
            check('Saat antivirus dimatikan, upload berstatus "unscanned"', r.status == 201 and r.json['data']['scan']['status'] == 'unscanned', r.body[:200])
            out = subprocess.run(scan_cmd, shell=True, capture_output=True, text=True, timeout=300)
            check('Scan ulang terjadwal berjalan', out.returncode == 0 and 'terdeteksi' in out.stdout, (out.stdout + out.stderr)[-300:])
            d = c_a2.get(f'/api/documents/{qid}').json['data']
            check('Dokumen terinfeksi dikarantina', d['scan']['status'] == 'infected' and not d['permissions']['download'], d.get('scan'))
            check('Dokumen karantina tidak bisa diunduh (423)', c_a1.get(f'/api/documents/{qid}/download').status == 423)
            check('Dokumen karantina tidak bisa dipreview (423)', c_a1.get(f'/api/documents/{qid}/preview').status == 423)
            check('Super admin pun tidak bisa mengunduh (423)', admin.get(f'/api/documents/{qid}/download').status == 423)
            r = c_a1.post('/api/clipboard/paste', {'mode': 'copy', 'items': [{'type': 'document', 'id': qid}], 'target': {'space': 'personal'}})
            check('Dokumen karantina tidak bisa disalin', r.status == 200 and r.json['done'] == 0, r.body[:200])
            check('Pemilik diberi notifikasi karantina',
                  any(n['type'] == 'virus' for n in c_a1.get('/api/notifications').json['data']))
            avd = admin.get('/api/admin/antivirus').json['data']
            check('Muncul di daftar karantina admin', any(q['id'] == qid for q in avd['quarantined']))
            check('Lepas karantina wajib menulis alasan (422)',
                  admin.post(f'/api/admin/antivirus/documents/{qid}/release', {'note': ''}).status == 422)
            check('User biasa tidak bisa melepas karantina (403)',
                  c_a1.post(f'/api/admin/antivirus/documents/{qid}/release', {'note': 'x'}).status == 403)
            r = admin.post(f'/api/admin/antivirus/documents/{qid}/release', {'note': 'Uji otomatis'})
            check('Super admin melepas karantina', r.status == 200 and c_a1.get(f'/api/documents/{qid}/download').status == 200, r.body[:200])
            r = admin.post('/api/admin/antivirus/rescan')
            check('Jadwalkan scan ulang semua', r.status == 200 and r.json['queued'] >= 1, r.body[:200])

    # ------------------------------------------------------------ branding
    group('Branding')
    svg = b'<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
    body, ctype = multipart({}, {'logo': ('logo.svg', svg)})
    r = admin.post('/api/settings/branding', raw=(body, ctype))
    check('Logo SVG berisi skrip ditolak 422', r.status == 422, r.status)
    body, ctype = multipart({}, {'logo': ('logo.png', b'bukan gambar')})
    check('File bukan gambar ditolak 422', admin.post('/api/settings/branding', raw=(body, ctype)).status == 422)
    body, ctype = multipart({}, {'logo': ('logo.png', b'\x89PNG')})
    check('User biasa tidak bisa ganti logo (403)', c_a1.post('/api/settings/branding', raw=(body, ctype)).status == 403)

    # ------------------------------------------------------------ server & header
    group('Server & header keamanan')
    home = anon.get('/', headers={'Accept': 'text/html'})
    check('Halaman utama memakai Content-Security-Policy', 'default-src' in home.headers.get('content-security-policy', ''))
    check('Header X-Frame-Options aktif', home.headers.get('x-frame-options', '').upper() in ('SAMEORIGIN', 'DENY'))
    check('Header X-Content-Type-Options aktif', home.headers.get('x-content-type-options') == 'nosniff')
    check('Versi server tidak dibocorkan', 'nginx/' not in home.headers.get('server', '') and 'x-powered-by' not in home.headers)
    check('Folder file tidak bisa diakses langsung', anon.get('/_protected/').status == 404)
    check('File tersembunyi (.env, .git) ditolak', anon.get('/.env').status in (403, 404) and anon.get('/.git/config').status in (403, 404))
    check('Endpoint API tidak dikenal → 404 JSON', anon.get('/api/tidak-ada').status == 404)
    check('Metode salah → 405', c_a1.request('PATCH', '/api/documents').status == 405)


# ---------------------------------------------------------------------------- bersih-bersih & laporan

def cleanup(admin, created):
    group('Bersih-bersih data uji')
    try:
        # Hapus permanen semua dokumen uji (lewat super admin).
        for d in admin.get('/api/documents?scope=accessible&per_page=100&q=').json.get('data', []):
            if d['department']['id'] in created['depts']:
                admin.delete(f"/api/documents/{d['id']}")
        for item in admin.get('/api/trash').json.get('data', []):
            if f'Uji {RID}' in item['location'] or RID in item['name'] or item['location'].startswith('Folder Saya'):
                admin.post('/api/trash/purge', {'type': item['type'], 'id': item['id']})
        # Dokumen di Folder Saya user uji & folder department uji.
        for dept in created['depts']:
            for f in admin.get(f'/api/folders?space=department&department_id={dept}').json.get('data', []):
                if f['parent_id'] is None:
                    admin.delete(f"/api/folders/{f['id']}")
        for item in admin.get('/api/trash').json.get('data', []):
            admin.post('/api/trash/purge', {'type': item['type'], 'id': item['id']}) if RID in json.dumps(item) or 'Uji ' in item['location'] else None
        ok_users = all(admin.delete(f'/api/users/{u}').status in (204, 404) for u in created['users'])
        ok_depts = all(admin.delete(f'/api/departments/{d}').status in (204, 404) for d in created['depts'])
        check('Data uji dihapus', ok_users and ok_depts, 'sebagian data uji masih tersisa (hapus manual user/department berawalan T' + RID + ')')
    except Exception as e:  # pragma: no cover
        check('Data uji dihapus', False, e)


def report():
    passed = sum(1 for r in results if r[2] == 'LULUS')
    failed = [r for r in results if r[2] == 'GAGAL']
    skipped = sum(1 for r in results if r[2] == 'LEWAT')
    print('\n' + '=' * 60)
    print(f'HASIL: {passed} lulus, {len(failed)} gagal, {skipped} dilewati (dari {len(results)} uji)')
    for g, n, _, d in failed:
        print(f'  GAGAL [{g}] {n}: {d}')
    out = os.environ.get('REPORT_JSON')
    if out:
        with open(out, 'w') as f:
            json.dump([{'group': g, 'name': n, 'status': s, 'detail': d} for g, n, s, d in results], f, ensure_ascii=False, indent=1)
    sys.exit(1 if failed else 0)


if __name__ == '__main__':
    main()
