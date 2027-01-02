#!/usr/bin/env bash
set -euo pipefail

echo "============================================================"
echo "  Scalenow Bd — Unified Brain Permanent Regression Gate"
echo "============================================================"

PHP_BIN="${PHP_BIN:-php}"

# 1. Syntax check across critical AI Unified Brain files
echo "[1/2] Running PHP lint on Unified Brain core services..."
for f in \
    app/Services/Ai/ConversationStateMachine.php \
    app/Services/Ai/MerchantPublicProfileService.php \
    app/Services/Ai/Pipeline/AiPipelineOrchestrator.php \
    app/Services/Ai/Pipeline/BrainRuleEngine.php \
    app/Services/Ai/Pipeline/ContextBuilder.php \
    app/Services/Ai/Pipeline/OutboundReplySender.php \
    app/Services/Ai/Pipeline/PolicyEngine.php \
    app/Services/Ai/Pipeline/ReplyGenerator.php \
    app/Services/Ai/Pipeline/ReplyValidator.php \
    app/Services/Ai/Pipeline/SummaryUpdater.php \
    app/Services/Ai/Pipeline/ToolLeakGuard.php \
    app/Services/Ai/Pipeline/UnderstandingService.php \
    app/Services/Ai/Tools/CreateOrderDraftTool.php \
    app/Services/Ai/Tools/UpdateOrderDetailsTool.php \
    app/Services/Ai/Tools/LookupOrderStatusTool.php \
    app/Services/Ai/Tools/GetShopPolicyTool.php \
    app/Services/Ai/Tools/SearchProductsTool.php \
    app/Services/Ai/FollowUp/FollowUpSettingsService.php \
    app/Services/Ai/FollowUp/FollowUpTriggerEngine.php \
    app/Services/Ai/FollowUp/FollowUpEligibilityEngine.php \
    app/Services/Ai/FollowUp/FollowUpMessageGenerator.php \
    app/Services/Ai/FollowUp/FollowUpSchedulerService.php \
    app/Jobs/Ai/ProcessAiFollowUpJob.php \
    app/Jobs/Ai/ProcessMetaWebhookJob.php \
    app/Jobs/Ai/SendZernioMessageJob.php \
    app/Models/AiFollowUp.php \
    app/Services/MetaGraphService.php \
    app/Services/ZernioService.php \
    app/Services/ChannelConnectionService.php \
    app/Services/Zernio/ZernioConnectService.php \
    app/Services/Zernio/ZernioDisconnectService.php \
    app/Services/Zernio/ZernioWebhookProcessor.php \
    app/Services/WhatsApp/WhatsAppSender.php \
    app/Http/Controllers/MetaWebhookController.php \
    app/Http/Controllers/ZernioWebhookController.php \
    app/Http/Controllers/ZernioConnectController.php \
    app/Http/Controllers/ChannelConnectionsController.php \
    app/Http/Controllers/WhatsAppWebhookController.php \
    app/Http/Controllers/WhatsAppSettingsController.php \
    app/Http/Controllers/AiFollowUpController.php
do
    "$PHP_BIN" -l "$f" >/dev/null
done
echo "      Lint PASSED."

# 2. Run mandatory permanent regression suite (fails hard on any regression)
echo "[2/2] Running mandatory Unified Brain + Phase 2-9 Regression Suites..."
SQLITE_FLAG=""
if ! "$PHP_BIN" -m | grep -qi "pdo_sqlite"; then
    SQLITE_FLAG="-d extension=pdo_sqlite"
fi

# shellcheck disable=SC2086
"$PHP_BIN" -d memory_limit=512M $SQLITE_FLAG vendor/bin/phpunit --testdox \
    tests/Feature/UnifiedBrainRegressionSuiteTest.php \
    tests/Feature/MultiSellerAiHardeningTest.php \
    tests/Feature/AiToolLeakGuardTest.php \
    tests/Feature/Phase2BaselineGuardTest.php \
    tests/Feature/Phase3SellerIsolationAdversarialTest.php \
    tests/Feature/Phase4SalesAgentIntelligenceTest.php \
    tests/Feature/Phase5ConversationMemoryAndJourneyTest.php \
    tests/Feature/Phase6BackendSalesActionsTest.php \
    tests/Feature/Phase7AutomaticFollowUpSystemTest.php \
    tests/Feature/Phase8CrossChannelIntegrationTest.php \
    tests/Feature/Phase9FullSystemSecurityAndRegressionTest.php

echo "============================================================"
echo "  REGRESSION GATE PASSED — SAFE FOR PRODUCTION DEPLOYMENT"
echo "============================================================"
