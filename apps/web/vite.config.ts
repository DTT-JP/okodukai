import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import {execFileSync} from 'child_process';
import fs from 'fs';
import path from 'path';
import {defineConfig} from 'vite';

// Web クライアントのバージョン（Actions では OKODUKAI_WEB_VERSION、Cloudflare Pages では git 履歴から算出）
function resolveWebVersion(): string {
  try {
    return execFileSync('node', [path.resolve(__dirname, '../../scripts/version.mjs'), 'web'], {encoding: 'utf8'}).trim() || 'dev';
  } catch {
    return 'dev';
  }
}

// Android パスキー用 /.well-known/assetlinks.json を、リポジトリ直下の android-app-links.json から生成する
function assetLinksPlugin() {
  return {
    name: 'okodukai-assetlinks',
    apply: 'build' as const,
    generateBundle(this: {emitFile: (f: {type: 'asset'; fileName: string; source: string}) => void}) {
      try {
        const j = JSON.parse(fs.readFileSync(path.resolve(__dirname, '../../android-app-links.json'), 'utf8'));
        const prints: string[] = (j.sha256_cert_fingerprints ?? []).map((s: string) => String(s).toUpperCase());
        if (!prints.length) {
          console.warn('[assetlinks] sha256_cert_fingerprints が空のため assetlinks.json は出力しません');
          return;
        }
        const body = (j.packages ?? []).map((pkg: string) => ({
          relation: ['delegate_permission/common.get_login_creds'],
          target: {namespace: 'android_app', package_name: pkg, sha256_cert_fingerprints: prints},
        }));
        this.emitFile({type: 'asset', fileName: '.well-known/assetlinks.json', source: JSON.stringify(body, null, 2) + '\n'});
      } catch (e) {
        console.warn('[assetlinks] 生成をスキップ:', e);
      }
    },
  };
}

export default defineConfig(() => {
  return {
    define: {
      __OKODUKAI_WEB_VERSION__: JSON.stringify(resolveWebVersion()),
    },
    plugins: [
      react(),
      tailwindcss(),
      assetLinksPlugin(),
      // Copies src/assets into dist/ so root-relative URLs like
      // "/src/assets/images/..." (e.g. generate_image output) still resolve
      // in production builds. Do not remove.
      {
        name: 'copy-unbundled-src-assets',
        apply: 'build',
        closeBundle(error?: Error): void {
          if (error) {
            return;
          }
          const distDir = path.resolve(__dirname, 'dist');
          const srcAssets = path.resolve(__dirname, 'src/assets');
          const distAssets = path.resolve(distDir, 'src/assets');
          if (fs.existsSync(distDir) && fs.existsSync(srcAssets)) {
            fs.cpSync(srcAssets, distAssets, {recursive: true, force: true});
          }
        },
      },
    ],
    // Pre-bundle pre-installed React hook libraries at boot so lazy discovery
    // with HMR disabled cannot split React across mismatched .vite/deps hashes.
    optimizeDeps: {
      include: ['react', 'react-dom', 'react-dom/client', 'lucide-react'],
    },
    resolve: {
      dedupe: ['react', 'react-dom'],
      alias: {
        '@': path.resolve(__dirname, '.'),
      },
    },
    server: {
      // HMR is disabled in AI Studio via DISABLE_HMR env var.
      // Do not modify—file watching is disabled to prevent flickering during agent edits.
      hmr: process.env.DISABLE_HMR !== 'true',
      // Disable file watching when DISABLE_HMR is true to save CPU during agent edits.
      watch: process.env.DISABLE_HMR === 'true' ? null : {},
    },
  };
});
