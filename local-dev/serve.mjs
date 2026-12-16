#!/usr/bin/env node
// Local static server for the pre-built Admin Panel (Frontend/dist) and
// Student Portal (Student Portal/dist). No npm install needed: Node 18+ only.
//
//   node local-dev/serve.mjs
//
// Layout (mirrors how the builds were compiled):
//   http://localhost:5173/              -> Student Portal  (built with base "/")
//   http://localhost:5173/admin/login   -> Admin Panel     (built with base "/dist/", routes under /admin)
//   /dist/*                             -> files from Frontend/dist
//   /api/*, /storage/*, /sanctum/*      -> proxied to the Laravel backend (BACKEND_URL)
//
// The bundles call http://127.0.0.1:8000 directly when opened on localhost,
// and same-origin /api/... otherwise (e.g. from another device on your LAN),
// which is why the proxy is here too.
//
// Env: PORT (default 5173), HOST (default 0.0.0.0), BACKEND_URL (default http://127.0.0.1:8000)

import http from 'node:http';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const ADMIN_DIR = path.join(root, 'Frontend', 'dist');
const PORTAL_DIR = path.join(root, 'Student Portal', 'dist');
const PORT = Number(process.env.PORT || 5173);
const HOST = process.env.HOST || '0.0.0.0';
const BACKEND = new URL(process.env.BACKEND_URL || 'http://127.0.0.1:8000');

const TYPES = {
  '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8', '.json': 'application/json', '.svg': 'image/svg+xml',
  '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif',
  '.webp': 'image/webp', '.ico': 'image/x-icon', '.woff': 'font/woff', '.woff2': 'font/woff2',
  '.ttf': 'font/ttf', '.map': 'application/json',
};

function sendFile(res, file, cache) {
  const type = TYPES[path.extname(file).toLowerCase()] || 'application/octet-stream';
  res.writeHead(200, { 'Content-Type': type, 'Cache-Control': cache ? 'public, max-age=31536000, immutable' : 'no-cache' });
  fs.createReadStream(file).pipe(res);
}

// Resolve a URL path inside dir, refusing anything that escapes it.
function fileIn(dir, rel) {
  const p = path.normalize(path.join(dir, rel));
  if (!p.startsWith(dir + path.sep)) return null;
  try { return fs.statSync(p).isFile() ? p : null; } catch { return null; }
}

function proxy(req, res) {
  const opts = {
    hostname: BACKEND.hostname, port: BACKEND.port || 80, path: req.url, method: req.method,
    headers: { ...req.headers, host: BACKEND.host },
  };
  const up = http.request(opts, (r) => { res.writeHead(r.statusCode, r.headers); r.pipe(res); });
  up.on('error', (e) => {
    res.writeHead(502, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify({ error: { code: 'backend_unreachable', message: `Backend at ${BACKEND.origin} is not reachable: ${e.message}` } }));
  });
  req.pipe(up);
}

const isAdminRoute = (p) => /^\/([a-z]{2}\/)?admin(\/|$)/.test(p);

http.createServer((req, res) => {
  const pathname = decodeURIComponent(new URL(req.url, 'http://x').pathname);

  if (/^\/(api|storage|sanctum)(\/|$)/.test(pathname)) return proxy(req, res);

  if (pathname.startsWith('/dist/')) {
    const f = fileIn(ADMIN_DIR, pathname.slice('/dist/'.length));
    if (f) return sendFile(res, f, pathname.startsWith('/dist/assets/'));
    res.writeHead(404); return res.end('Not found');
  }

  if (isAdminRoute(pathname)) {
    const f = fileIn(ADMIN_DIR, pathname.replace(/^\/([a-z]{2}\/)?admin\//, ''));
    if (f && !f.endsWith('index.html')) return sendFile(res, f, false); // e.g. /admin/logo.jpg
    return sendFile(res, path.join(ADMIN_DIR, 'index.html'), false);
  }

  const f = pathname !== '/' && fileIn(PORTAL_DIR, pathname);
  if (f) return sendFile(res, f, pathname.startsWith('/assets/'));
  return sendFile(res, path.join(PORTAL_DIR, 'index.html'), false); // SPA fallback
}).listen(PORT, HOST, () => {
  console.log(`Student Portal: http://localhost:${PORT}/`);
  console.log(`Admin Panel:    http://localhost:${PORT}/admin/login`);
  console.log(`Backend:        ${BACKEND.origin}  (proxied for /api, /storage, /sanctum)`);
});
