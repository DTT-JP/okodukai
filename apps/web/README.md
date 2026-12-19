# お小遣い帳 Web クライアント（modern）

React + Vite + Tailwind 製の Web クライアントです。

## ローカル開発

```bash
npm install
cp .env.example .env   # OKODUKAI_API_URL を必要に応じて変更
npm run dev            # Express プロキシ付き Vite 開発サーバー（http://localhost:3000）
```

開発時はブラウザ → `/api/okodukai`（`server.ts` のプロキシ）→ 本番 API の経路で Cookie を中継します。

## 本番ビルド（Cloudflare Pages）

```bash
npm run build          # dist/ に出力
```

本番ビルドでは `.env.production` の `VITE_OKODUKAI_API_BASE` により API へ直接接続します。
