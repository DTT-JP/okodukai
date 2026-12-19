<?php
// Android 署名証明書(SHA-256)の許可リスト。デプロイ時に CI が android-app-links.json から生成して上書きします。
// 空のままだと Android ネイティブのパスキーは「オリジン不一致」で拒否されます（fail-closed）。
return [];
