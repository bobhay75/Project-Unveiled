#!/usr/bin/env python3
"""Check the customer status route on an isolated PHP server with no provider calls."""

import http.client
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
from urllib.parse import urlencode

ROOT = Path(__file__).resolve().parents[2]
ROUTE = '/services/script-order.php'
HOST = 'fixture.example.invalid'

with tempfile.TemporaryDirectory(prefix='script-order-http-') as temporary:
    private = Path(temporary) / 'private'
    token = subprocess.check_output(
        ['php', str(ROOT / 'tests/services/script-order-contract.php'), str(private)], text=True
    ).strip()
    server_fixture = Path(temporary) / 'security-context.php'
    server_fixture.write_text(
        '<?php $_SERVER["HTTPS"] = "on"; '
        'if (($_SERVER["HTTP_X_FIXTURE_OWNER"] ?? "") === "fixture") $_SERVER["REMOTE_USER"] = "fixture";'
    )
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        port = listener.getsockname()[1]

    log = (Path(temporary) / 'server.log').open('w')
    server = subprocess.Popen(
        ['php', '-d', f'auto_prepend_file={server_fixture}', '-d', 'disable_functions=curl_exec',
         '-S', f'127.0.0.1:{port}', '-t', str(ROOT)],
        env={**os.environ, 'BOBSOME1_SCRIPT_ORDER_CONFIG': str(private / 'config.php')},
        stdout=log, stderr=log,
    )

    def request(method='GET', data=None, **headers):
        defaults = {'Host': HOST, 'X-Fixture-Owner': 'fixture'}
        if data is not None:
            defaults.update({'Content-Type': 'application/x-www-form-urlencoded', 'Origin': 'https://' + HOST})
        defaults.update(headers)
        client = http.client.HTTPConnection('127.0.0.1', port, timeout=4)
        try:
            client.request(method, ROUTE, urlencode(data) if data is not None else None, defaults)
            response = client.getresponse()
            return response.status, dict(response.getheaders()), response.read().decode()
        finally:
            client.close()

    try:
        for _ in range(50):
            try:
                status, headers, content = request()
                break
            except OSError:
                time.sleep(0.1)
        else:
            raise AssertionError('PHP server failed to start')
        assert status == 200 and 'Private access code' in content
        assert 'no-store' in headers['Cache-Control'] and headers['Referrer-Policy'] == 'same-origin'
        assert request(**{'X-Fixture-Owner': '', 'Host': HOST})[0] == 404
        assert request(**{'Host': 'bobsome1.com'})[0] == 404
        assert request('PUT')[0] == 405
        assert request('POST', {'token': token}, Origin='https://other.example.invalid')[0] == 403
        assert request('POST', {'token': token + 'x'})[0] == 403
        status, _, content = request('POST', {'token': token})
        assert status == 200 and 'Download my script' in content
        assert 'SYNTHETIC PRIVATE SCRIPT' not in content
        status, _, content = request('POST', {'token': token, 'action': 'download'})
        assert status == 503 and 'SYNTHETIC PRIVATE SCRIPT' not in content
        print('Message-to-Script HTTP passed: scoped sandbox access, private headers, origin and capability validation, status and fail-closed download.')
    finally:
        server.terminate()
        server.wait(timeout=5)
        log.close()
