#!/usr/bin/env bash
set -euo pipefail

echo "============================================================"
echo "  Scalenow Bd — Unified Brain Permanent Regression Gate"
echo "============================================================"

PHP_BIN="${PHP_BIN:-php}"

# 1. Syntax check across critical AI Unified Brain files
echo "[1/2] Running PHP lint on Unified Brain core services..."
for f in \
    app/Services/Ai/MerchantPublicProfileService.php \
    app/Services/Ai/Pipeline/ContextBuilder.php \
    app/Services/Ai/Pipeline/PolicyEngine.php \
    app/Services/Ai/Pipeline/ReplyGenerator.php \
    app/Services/Ai/Pipeline/ReplyValidator.php \
    app/Services/Ai/Pipeline/ToolLeakGuard.php \
    app/Services/Ai/Tools/CreateOrderDraftTool.php \
    app/Services/Ai/Tools/UpdateOrderDetailsTool.php \
    app/Services/Ai/Tools/LookupOrderStatusTool.php \
    app/Services/Ai/Tools/GetShopPolicyTool.php \
    app/Services/Ai/Tools/SearchProductsTool.php
do
    "$PHP_BIN" -l "$f" >/dev/null
done
echo "      Lint PASSED."

# 2. Run mandatory permanent regression suite (fails hard on any regression)
echo "[2/2] Running mandatory 12-area Unified Brain Regression Suite..."
SQLITE_FLAG=""
if ! "$PHP_BIN" -m | grep -qi "pdo_sqlite"; then
    SQLITE_FLAG="-d extension=pdo_sqlite"
fi

# shellcheck disable=SC2086
"$PHP_BIN" -d memory_limit=512M $SQLITE_FLAG vendor/bin/phpunit --testdox \
    tests/Feature/UnifiedBrainRegressionSuiteTest.php \
    tests/Feature/MultiSellerAiHardeningTest.php \
    tests/Feature/AiToolLeakGuardTest.php

echo "============================================================"
echo "  REGRESSION GATE PASSED — SAFE FOR PRODUCTION DEPLOYMENT"
echo "============================================================"
