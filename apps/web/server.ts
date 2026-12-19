import 'dotenv/config';
import express from 'express';
import type { Request, Response } from 'express';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);

const DEFAULT_UPSTREAM_URL = 'https://api.dttjp.com/okodukai/v1/api.php';
const ALLOWED_PROXY_METHODS = new Set(['GET', 'POST']);

function resolveUpstreamUrl(): URL {
  const raw = (process.env.OKODUKAI_API_URL || DEFAULT_UPSTREAM_URL).trim();
  const parsed = new URL(raw);
  if (parsed.protocol !== 'https:') {
    throw new Error('OKODUKAI_API_URL must use https protocol');
  }
  const host = parsed.hostname.toLowerCase();
  if (
    host === 'localhost' ||
    host === '127.0.0.1' ||
    host === '::1' ||
    host.startsWith('169.254.') ||
    host.startsWith('10.') ||
    host.startsWith('192.168.')
  ) {
    throw new Error('OKODUKAI_API_URL cannot target private or loopback addresses');
  }
  return parsed;
}

const UPSTREAM_BASE = resolveUpstreamUrl();

function rewriteSetCookie(rawCookie: string, isHttps: boolean): string {
  const parts = rawCookie
    .split(';')
    .map((p) => p.trim())
    .filter(Boolean);
  if (parts.length === 0) return rawCookie;

  const [nameValue, ...attrs] = parts;
  const kept: string[] = [];

  for (const attr of attrs) {
    const lower = attr.toLowerCase();
    if (
      lower.startsWith('domain=') ||
      lower.startsWith('path=') ||
      lower.startsWith('samesite=') ||
      lower === 'secure' ||
      lower === 'partitioned'
    ) {
      continue;
    }
    kept.push(attr);
  }

  kept.push('Path=/');
  if (isHttps) {
    kept.push('Secure');
    kept.push('SameSite=None');
    kept.push('Partitioned');
  } else {
    kept.push('SameSite=Lax');
  }

  return [nameValue, ...kept].join('; ');
}

function isRequestHttps(req: Request): boolean {
  if (req.secure) return true;
  const xfProto = req.get('x-forwarded-proto');
  if (!xfProto) return false;
  return xfProto.split(',')[0].trim().toLowerCase() === 'https';
}

async function proxyOkodukai(req: Request, res: Response): Promise<void> {
  if (!ALLOWED_PROXY_METHODS.has(req.method)) {
    res.status(405).json({ ok: false, error: '許可されていないメソッドです。' });
    return;
  }

  const targetUrl = new URL(UPSTREAM_BASE.toString());
  for (const [key, val] of Object.entries(req.query)) {
    if (typeof val === 'string') {
      targetUrl.searchParams.set(key, val);
    } else if (Array.isArray(val) && typeof val[0] === 'string') {
      targetUrl.searchParams.set(key, val[0]);
    }
  }

  const headers = new Headers();
  const upstreamOrigin = UPSTREAM_BASE.origin === 'https://api.dttjp.com'
    ? 'https://okodukai.dttjp.com'
    : UPSTREAM_BASE.origin;

  headers.set('Origin', upstreamOrigin);
  headers.set('Referer', `${upstreamOrigin}/`);
  headers.set('X-Requested-With', 'XMLHttpRequest');

  const reqCookie = req.get('cookie');
  if (reqCookie) headers.set('Cookie', reqCookie);

  const reqCsrf = req.get('x-csrf-token');
  if (reqCsrf) headers.set('X-CSRF-Token', reqCsrf);

  const reqContentType = req.get('content-type');
  if (reqContentType && req.method === 'POST') {
    headers.set('Content-Type', reqContentType);
  }

  const reqAccept = req.get('accept');
  if (reqAccept) headers.set('Accept', reqAccept);

  const clientIp = req.ip;
  if (clientIp) headers.set('X-Forwarded-For', clientIp);

  let body: Buffer | undefined;
  if (req.method === 'POST') {
    if (Buffer.isBuffer(req.body)) {
      body = req.body;
    } else if (typeof req.body === 'string') {
      body = Buffer.from(req.body, 'utf-8');
    }
  }

  try {
    const upstreamRes = await fetch(targetUrl.toString(), {
      method: req.method,
      headers,
      body: body ? new Uint8Array(body) : undefined,
      redirect: 'manual',
    });

    const httpsClient = isRequestHttps(req);
    const setCookies =
      typeof upstreamRes.headers.getSetCookie === 'function'
        ? upstreamRes.headers.getSetCookie()
        : [];
    if (setCookies.length > 0) {
      res.setHeader(
        'Set-Cookie',
        setCookies.map((c) => rewriteSetCookie(c, httpsClient))
      );
    }

    const contentType = upstreamRes.headers.get('content-type');
    if (contentType) res.setHeader('Content-Type', contentType);

    const contentDisposition = upstreamRes.headers.get('content-disposition');
    if (contentDisposition) res.setHeader('Content-Disposition', contentDisposition);

    res.setHeader('Cache-Control', 'no-store');

    const payload = Buffer.from(await upstreamRes.arrayBuffer());
    res.status(upstreamRes.status).send(payload);
  } catch (err) {
    console.error('[okodukai-proxy] upstream error:', err instanceof Error ? err.message : err);
    res.status(502).json({
      ok: false,
      error: 'APIサーバー（api.dttjp.com）との通信に失敗しました。',
    });
  }
}

async function startServer(): Promise<void> {
  const app = express();
  app.set('trust proxy', 1);
  app.disable('x-powered-by');

  app.all(
    '/api/okodukai',
    express.raw({ type: '*/*', limit: '6mb' }),
    (req, res) => {
      void proxyOkodukai(req, res);
    }
  );

  const isProd = process.env.NODE_ENV === 'production';
  if (!isProd) {
    const { createServer: createViteServer } = await import('vite');
    const vite = await createViteServer({
      server: { middlewareMode: true },
      appType: 'spa',
    });
    app.use(vite.middlewares);
  } else {
    const distDir = path.resolve(__dirname, 'dist');
    app.use(express.static(distDir, { index: false }));
    app.get('*', (_req, res) => {
      const indexHtml = path.join(distDir, 'index.html');
      if (fs.existsSync(indexHtml)) {
        res.sendFile(indexHtml);
      } else {
        res.status(404).send('Build output not found');
      }
    });
  }

  const port = Number(process.env.PORT || 3000);
  app.listen(port, '0.0.0.0', () => {
    console.log(`Server listening on http://0.0.0.0:${port}`);
  });
}

void startServer();
