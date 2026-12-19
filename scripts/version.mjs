#!/usr/bin/env node
// Okodukai バージョン計算（依存なし・全て git 履歴から決定的に算出）
//
//   node scripts/version.mjs release [--sha SHA] [--github-output]
//   node scripts/version.mjs dev     [--sha SHA] [--github-output]
//   node scripts/version.mjs web                      (Vite/Pages ビルド用: 文字列だけ出力)
//   node scripts/version.mjs write-backend <out.php> <releaseVersion>
//
// リリース番号   = YYYY.MM.DD.N  （日付はJST。N = mainのfirst-parent履歴での「その日のコミット通し番号」）
//                 → タグや Actions の進行状況に依存しないので、Cloudflare Pages のビルドと
//                   Actions のリリースが必ず同じ番号になる（mainに1回マージするだけで揃う）。
// versionCode    = mainのfirst-parentコミット総数（リリース側の連番）
// dev:  base = 最新のリリースタグ / n = base からのコミット数 / versionCode = devのfirst-parentコミット総数
import { execFileSync } from 'node:child_process';
import { appendFileSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const git = (...a) => execFileSync('git', a, { cwd: process.env.OKODUKAI_REPO || process.cwd(), encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
const tryGit = (...a) => { try { return git(...a); } catch { return ''; } };

const TAG_RE = /^\d{4}\.\d{2}\.\d{2}\.\d+$/;

export function jstDate(iso) {
  const d = new Date(Date.parse(iso) + 9 * 3600 * 1000);
  return d.toISOString().slice(0, 10).replace(/-/g, '.');
}

function ensureHistory() {
  if (tryGit('rev-parse', '--is-shallow-repository') === 'true') {
    try { git('fetch', '--unshallow', '--quiet', 'origin'); } catch { /* 失敗しても続行 */ }
  }
  return tryGit('rev-parse', '--is-shallow-repository') !== 'true';
}

export function releaseInfo(sha = 'HEAD') {
  const full = git('rev-parse', sha);
  const complete = ensureHistory();
  const date = jstDate(git('show', '-s', '--format=%cI', full));
  const lines = git('log', '--first-parent', '--format=%cI', full).split('\n').filter(Boolean);
  const n = lines.filter((l) => jstDate(l) === date).length;
  const code = lines.length;
  return {
    version: complete ? `${date}.${n}` : `${date}.x`,
    date, n, code, sha: full, short: full.slice(0, 7), complete,
  };
}

export function latestReleaseTag(sha = 'HEAD') {
  const tags = tryGit('tag', '-l').split('\n').filter((t) => TAG_RE.test(t));
  const sorted = tags.sort((a, b) => {
    const pa = a.split('.').map(Number), pb = b.split('.').map(Number);
    for (let i = 0; i < 4; i++) if (pa[i] !== pb[i]) return pb[i] - pa[i];
    return 0;
  });
  return sorted[0] || '';
}

export function devInfo(sha = 'HEAD') {
  const full = git('rev-parse', sha);
  const base = latestReleaseTag();
  const n = Number(base ? tryGit('rev-list', '--count', full, `^${base}`) : tryGit('rev-list', '--count', full)) || 0;
  const code = Number(git('rev-list', '--first-parent', '--count', full));
  const baseLabel = base || '0.0.0.0';
  const short = full.slice(0, 7);
  return {
    base: baseLabel, n, code, sha: full, short,
    version: `${baseLabel}-${n}`,            // Android versionName は "dev <version>"
    display: `dev ${baseLabel}-${n}`,
    name: `Okodukai Dev ${baseLabel}-${n}-${short}`,
  };
}

export function webVersion() {
  if (process.env.OKODUKAI_WEB_VERSION) return process.env.OKODUKAI_WEB_VERSION;
  const cfBranch = process.env.CF_PAGES_BRANCH;
  try {
    if (cfBranch && cfBranch !== 'main') return `dev-${git('rev-parse', '--short=7', 'HEAD')}`;
    if (cfBranch === 'main') return releaseInfo('HEAD').version;
  } catch { /* fallthrough */ }
  return 'dev';
}

export function apiVersions() {
  const j = JSON.parse(readFileSync(path.join(root, 'api-versions.json'), 'utf8'));
  return { current: String(j.current), legacy: (j.legacy || []).map(String) };
}

export function backendVersionPhp(releaseVersion) {
  const api = apiVersions();
  const q = (s) => `'${String(s).replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`;
  return `<?php
// CI が自動生成します（scripts/version.mjs）。手で編集しても次のデプロイで上書きされます。
if (!defined('OKODUKAI_RELEASE_VERSION'))     define('OKODUKAI_RELEASE_VERSION', ${q(releaseVersion)});
if (!defined('OKODUKAI_API_VERSION'))         define('OKODUKAI_API_VERSION', ${q(api.current)});
if (!defined('OKODUKAI_API_LEGACY_VERSIONS')) define('OKODUKAI_API_LEGACY_VERSIONS', ${q(api.legacy.join(','))});
`;
}

export function androidLinks() {
  const j = JSON.parse(readFileSync(path.join(root, 'android-app-links.json'), 'utf8'));
  return { packages: j.packages || [], fingerprints: (j.sha256_cert_fingerprints || []).map((f) => String(f).toUpperCase()) };
}

export function androidFingerprintsPhp() {
  const list = androidLinks().fingerprints.map((f) => `    '${f.replace(/[^0-9A-F:]/g, '')}',`).join('\n');
  return `<?php
// CI が自動生成します（android-app-links.json）。Android パスキーの origin 許可リスト。
return [
${list}
];
`;
}

function out(obj, ghOutput) {
  if (ghOutput && process.env.GITHUB_OUTPUT) {
    appendFileSync(process.env.GITHUB_OUTPUT, Object.entries(obj).map(([k, v]) => `${k}=${v}`).join('\n') + '\n');
  }
  console.log(JSON.stringify(obj, null, 2));
}

const isMain = process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url);
if (isMain) {
  const [cmd, ...rest] = process.argv.slice(2);
  const flag = (f) => rest.includes(f);
  const opt = (f, d) => (rest.includes(f) ? rest[rest.indexOf(f) + 1] : d);
  const sha = opt('--sha', 'HEAD');
  if (cmd === 'release') out(releaseInfo(sha), flag('--github-output'));
  else if (cmd === 'dev') out(devInfo(sha), flag('--github-output'));
  else if (cmd === 'web') process.stdout.write(webVersion());
  else if (cmd === 'write-backend') {
    writeFileSync(rest[0], backendVersionPhp(rest[1]));
    writeFileSync(path.join(path.dirname(rest[0]), 'android_fingerprints.php'), androidFingerprintsPhp());
  }
  else { console.error('usage: version.mjs release|dev|web|write-backend'); process.exit(2); }
}
