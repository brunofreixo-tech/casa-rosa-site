"""Servidor falso da EVO API para testar o caminho HTTP do robô (Basic auth, parâmetros, erros)."""
import base64, http.server, json, os, sys, urllib.parse
FIX = sys.argv[2]
LOG = sys.argv[3]
class H(http.server.BaseHTTPRequestHandler):
    def log_message(self, *a): pass
    def do_GET(self):
        u = urllib.parse.urlparse(self.path); q = urllib.parse.parse_qs(u.query)
        with open(LOG, 'a') as f: f.write(json.dumps({'path': u.path, 'q': q, 'auth': self.headers.get('Authorization')}) + '\n')
        if self.headers.get('Authorization') != 'Basic ' + base64.b64encode(b'casarosa:tok-certo').decode():
            self.send_response(401); self.end_headers(); self.wfile.write(b'{"message":"unauthorized"}'); return
        arq = os.path.join(FIX, q['date'][0] + '.json')
        body = open(arq, 'rb').read() if os.path.exists(arq) else b'[]'
        self.send_response(200); self.send_header('Content-Type', 'application/json'); self.end_headers(); self.wfile.write(body)
http.server.HTTPServer(('127.0.0.1', int(sys.argv[1])), H).serve_forever()
