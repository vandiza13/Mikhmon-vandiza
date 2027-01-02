#!/usr/bin/env python3
"""Mock agent VPN untuk staging lokal.

Memverifikasi tanda tangan HMAC permintaan aplikasi dan membalas JSON
bertanda tangan seperti agent asli. Material yang dikembalikan hanya
material uji, bukan kunci nyata. Jalankan dengan token yang sama
dengan MIKHMON_VPN_AGENT_TOKEN staging:

    MIKHMON_VPN_AGENT_TOKEN=token-uji-panjang python3 tests/mock_vpn_agent.py 18797
"""
import hashlib
import hmac
import json
import os
import sys
from http.server import BaseHTTPRequestHandler, HTTPServer

TOKEN = os.environ.get('MIKHMON_VPN_AGENT_TOKEN', '')
PORT = int(sys.argv[1]) if len(sys.argv) > 1 else 18797


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_POST(self):
        body = self.rfile.read(int(self.headers.get('Content-Length', '0')))
        timestamp = self.headers.get('X-Mikhmon-Timestamp', '')
        nonce = self.headers.get('X-Mikhmon-Nonce', '')
        signature = self.headers.get('X-Mikhmon-Signature', '')
        expected = hmac.new(
            TOKEN.encode(),
            ('POST\n' + self.path + '\n' + timestamp + '\n' + nonce + '\n').encode() + body,
            hashlib.sha256).hexdigest()
        if not TOKEN or not hmac.compare_digest(expected, signature):
            payload = {'ok': False, 'error': 'tanda tangan tidak valid'}
            return self.reply(payload, 403, nonce)
        data = json.loads(body or b'{}')
        snapshot = data.get('snapshot') or {}
        version = int(snapshot.get('version') or data.get('snapshot_version') or 0)
        payload = {
            'ok': True,
            'applied_version': version,
            'hub_public_key': 'B' * 43 + '=',
            'ca_fingerprint': 'mock-ca-fingerprint',
        }
        if self.path == '/v1/provision':
            peer = data.get('peer') or {}
            if peer.get('protocol') == 'openvpn':
                payload['material'] = {
                    'username': 'mock-user',
                    'password': 'mock-password',
                    'ca_pem': '-----BEGIN CERTIFICATE-----\nMOCKCA\n-----END CERTIFICATE-----',
                    'cert_pem': '-----BEGIN CERTIFICATE-----\nMOCKCERT\n-----END CERTIFICATE-----',
                    'key_pem': '-----BEGIN PRIVATE KEY-----\nMOCKKEY\n-----END PRIVATE KEY-----',
                    'cert_fingerprint': 'mock-cert-fingerprint',
                }
            else:
                payload['material'] = {
                    'private_key': 'A' * 43 + '=',
                    'preshared_key': 'C' * 43 + '=',
                    'public_key': 'D' * 43 + '=',
                    'hub_public_key': 'B' * 43 + '=',
                }
        if self.path == '/v1/god-rotate':
            payload['god_fingerprint'] = 'mock-god-fingerprint'
            payload['applied_version'] = version
        self.reply(payload, 200, nonce)

    def reply(self, payload, status, nonce=''):
        body = json.dumps(payload).encode()
        mac_input = (nonce + '\n' + str(status) + '\n').encode() + body if nonce else body
        signature = hmac.new(TOKEN.encode(), mac_input, hashlib.sha256).hexdigest()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('X-Mikhmon-Signature', signature)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)


if __name__ == '__main__':
    if len(TOKEN) < 32:
        raise SystemExit('MIKHMON_VPN_AGENT_TOKEN minimal 32 karakter')
    HTTPServer(('127.0.0.1', PORT), Handler).serve_forever()
