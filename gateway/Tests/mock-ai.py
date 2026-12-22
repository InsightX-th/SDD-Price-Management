"""Loopback-only synthetic OpenAI response. Never connects to any real AI."""
import json
from http.server import BaseHTTPRequestHandler, HTTPServer

class Handler(BaseHTTPRequestHandler):
    def response(self, status, body):
        payload = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(payload)))
        self.end_headers()
        self.wfile.write(payload)

    def do_GET(self):
        if self.headers.get("Authorization") != "Bearer fixture-key":
            return self.response(401, {})
        if self.path == "/v1/models":
            return self.response(200, {"data": [{"id": "fixture"}]})
        self.response(404, {})

    def do_POST(self):
        if self.path.endswith("/transient403"):
            return self.response(403, {"error": "temporary edge denial"})
        if self.headers.get("Authorization") != "Bearer fixture-key":
            return self.response(401, {})
        if self.path != "/v1/chat/completions":
            return self.response(404, {})
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        if body["model"] != "fixture":
            return self.response(404, {})
        result = {"items": [{"sku": "MOCK-ONLY", "model": "Fixture", "price": 4242, "kind": "fixed"}]}
        self.response(200, {"choices": [{"message": {"content": json.dumps(result)}}]})

if __name__ == "__main__":
    HTTPServer(("127.0.0.1", 18082), Handler).serve_forever()
