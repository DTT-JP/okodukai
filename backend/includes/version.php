<?php
// リリース番号とAPI契約バージョン。デプロイ時に CI(scripts/version.mjs) が上書き生成します。
// ここは「CIを通さずに置いたとき」の既定値です（config.php とは独立。config は転送されないため）。
if (!defined('OKODUKAI_RELEASE_VERSION'))     define('OKODUKAI_RELEASE_VERSION', 'dev');
if (!defined('OKODUKAI_API_VERSION'))         define('OKODUKAI_API_VERSION', 'v1');
if (!defined('OKODUKAI_API_LEGACY_VERSIONS')) define('OKODUKAI_API_LEGACY_VERSIONS', '');
