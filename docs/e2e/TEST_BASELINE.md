# Scalenow Bd — PHPUnit টেস্ট বেসলাইন (ধাপ ০)

**তারিখ:** ২০২৬-১২-২৬ | **বেসলাইন কমিট:** `bcc20a8` (`ui-redesign`)  
**লোকাল এনভায়রনমেন্ট:** PHP 8.3.33 (Windows, `ext-zip` অনুপস্থিত, Windows OpenSSL), `.env` ডিফল্টে `SIMULATION_MODE=true`  
**বেসলাইন সংখ্যা:** মোট **১,৫৩৬** টেস্ট | **১,৫০৫** পাস | **৩০** ফেইল | **১** এরর | **০** স্কিপ | **১৭,৯২৩** অ্যাসারশন (`387.4s`)

---

## ১. আগের রিপোর্টে বাদ পড়া ৪টিসহ ৩০টি ব্যর্থ টেস্টের পূর্ণ শ্রেণিবিন্যাস (`৩০ = ৩০`)

| শ্রেণি | সংখ্যা | টেস্ট নম্বর (নিচের তালিকা) | কারণ |
|---|---:|---|---|
| ক. `SIMULATION_MODE=true` জনিত `zernio` প্রপ লিক টেস্ট | **৬** | #9, #10, #27, #28, #29, #30 | লোকাল `.env`-এ `SIMULATION_MODE=true` থাকায় `Simulation::prop()` ইনর্শিয়া প্রপে `/admin/settings/zernio` পাঠায়। নিচে `SIMULATION_MODE=false`-এ প্রমাণসহ যাচাইকৃত। |
| খ. অ্যাডমিন বনাম সেলার লকডাউন / `ADMIN_SHOP` অপসারণ | **৬** | #7, #12, #14, #23, #25, #26 | আগে অ্যাডমিন সরাসরি সেলার পেজ/নিজস্ব শপে ঢুকত; কঠোর লকডাউনের পর `403` বা মেনু পরিবর্তিত হয়েছে। |
| গ. পুরোনো প্লেসহোল্ডার মডিউল রুট (`Round3FixBatchTest`) | **৪** | #18, #19, #20, #21 | `/module/*` প্লেসহোল্ডার রুটগুলো আসল মডিউল যুক্ত হওয়ায় অপসারিত/রিডাইরেক্টেড। |
| ঘ. কুরিয়ার তালিকা আপডেট (`CourierDiscoveryTest`) | **৩** | #2, #3, #4 | পুরোনো টেস্ট ৪টি API কুরিয়ার আশা করে; পরে REDX যুক্ত হয়ে ৫টি হয়েছে। |
| ঙ. কুরিয়ার CRUD ও লোকাল `ext-zip` (`DeliveryCourierCrudTest`) | **২** | #5, #6 | #5 ফ্ল্যাশ `errors` কী বদলেছে; #6 লোকালে `ZipArchive` নেই (সিমুলেশনের PHP 8.4-এ `ext-zip` আছে)। |
| চ. Ads ও Customer Details (`AdsModuleTest`, `Module10AdsCustomersTest`) | **২** | #1, #8 | #1 `AdsHelp.jsx` স্ট্যাটিক টেক্সট বদলেছে; #8-এর বিস্তারিত বিশ্লেষণ নিচে ধারা ৩-এ। |
| ছ. `Part2SellerFullE2eTest` (উইজার্ড ও পেজ সংখ্যা) | **২** | #16, #17 | স্টোরফ্রন্ট উইজার্ড `edit` কী ও সেলার পেজ সংখ্যা (`68` বনাম `69`) হালনাগাদ হয়েছে। |
| জ. `Part2DeepScanFullCycleTest` (কল সেন্টার মেনু ও `/reports` কোয়েরি) | **২** | #13, #15 | #13 `/call-center/missed` মেনু লুকানো; #15 `/reports`-এ **২১৫ কোয়েরি** (`< 150` সীমা — পাইলটের পর অপ্টিমাইজ করতে হবে)। |
| ঝ. সেটিংস ও SMS পুরোনো অ্যাসারশন | **৩** | #11, #22, #24 | #11 SMS ব্যালেন্স/ডেমো মোড; #22 সেশন `success` কী; #24 ডিফল্ট `marketing_sms.rate` `0` বনাম `1.75`। |
| **মোট ফেইল** | **৩০** | **#1 থেকে #30** | **আগের রিপোর্টে শ্রেণি-ছকে #7, #11, #13, #14 বা গ্রুপ গুনতির ৪টি আলাদা দেখানো হয়নি — এখানে সম্পূর্ণ ৩০টিই তালিকাভুক্ত।** |
| **মোট এরর** | **১** | **E1** | `WebPushTest:118` — Windows OpenSSL-এ EC key তৈরি ব্যর্থ (`Unable to create the key`)। |

---

## ২. ৩০টি ব্যর্থ টেস্ট ও ১টি এররের হুবহু তালিকা

1. `Tests\Feature\AdsModuleTest::test_tiktok_page_has_numbered_instructions_and_video` (`tests/Feature/AdsModuleTest.php:164`) — `AdsHelp.jsx`-এর স্ট্যাটিক টেক্সট মেলেনি।
2. `Tests\Feature\CourierDiscoveryTest::test_fresh_shop_sees_every_api_courier_as_unconnected` (`tests/Feature/CourierDiscoveryTest.php:56`) — ৪টি API কুরিয়ার আশা করে, এখন ৫টি (REDX সহ)।
3. `Tests\Feature\CourierDiscoveryTest::test_connected_and_inactive_connections_are_handled` (`tests/Feature/CourierDiscoveryTest.php:80`) — অ্যারেতে `'REDX'` আছে।
4. `Tests\Feature\CourierDiscoveryTest::test_ready_to_ship_page_carries_the_unconnected_list` (`tests/Feature/CourierDiscoveryTest.php:108`) — `unconnectedCouriers` সাইজ `5` বনাম প্রত্যাশিত `4`।
5. `Tests\Feature\DeliveryCourierCrudTest::test_courier_connect_crud_duplicate_default_rules_delete` (`tests/Feature/DeliveryCourierCrudTest.php:68`) — সেশনে `errors` কী অনুপস্থিত।
6. `Tests\Feature\DeliveryCourierCrudTest::test_ledger_statement_payment_pull_dispute_money` (`tests/Feature/DeliveryCourierCrudTest.php:223`) — লোকাল PHP 8.3-এ `Class "ZipArchive" not found` (`500` বনাম `200`)।
7. `Tests\Feature\E2eAdminLifecycleTest::test_admin_first_to_last_real_lifecycle` (`tests/Feature/E2eAdminLifecycleTest.php:395`) — মেনুতে `'Staff & Roles'` অনুপস্থিত।
8. `Tests\Feature\Module10AdsCustomersTest::test_customer_full_details_report_and_loyalty_points_lifecycle` (`tests/Feature/Module10AdsCustomersTest.php:259`) — `smsSummary.sent` `7 === 1` (বিস্তারিত নিচে ধারা ৩-এ)।
9. `Tests\Feature\Module4PosTest::test_pos_due_reminder_template_and_single_and_bulk_sms_with_24h_dedupe_and_tenancy` (`tests/Feature/Module4PosTest.php:285`) — লোকাল `SIMULATION_MODE=true`-তে সেলার প্রপে `zernio`।
10. `Tests\Feature\Module7MessagesTest::test_q6_new_001_seller_html_and_translations_never_leak_zernio` (`tests/Feature/Module7MessagesTest.php:208`) — লোকাল `SIMULATION_MODE=true`-তে সেলার প্রপে `zernio`।
11. `Tests\Feature\OrdersCrudPartATest::test_sms_types_fail_safely_without_balance_and_block_rules` (`tests/Feature/OrdersCrudPartATest.php:534`) — সেশনে `error` কী অনুপস্থিত।
12. `Tests\Feature\Part1AdminE2eFixesTest::test_admin_hidden_menus_and_sidebar_counts_use_admin_shop` (`tests/Feature/Part1AdminE2eFixesTest.php:89`) — অ্যাডমিন মেনুতে `'Ads'`।
13. `Tests\Feature\Part2DeepScanFullCycleTest::test_design_fixes_e2e_approve_now_sidebar_dedupe_maintenance_admin_login_and_hand_delivery` (`tests/Feature/Part2DeepScanFullCycleTest.php:120`) — সাইডবারে `/call-center/missed` অনুপস্থিত।
14. `Tests\Feature\Part2DeepScanFullCycleTest::test_view_as_deducts_seller_point_and_admin_own_shop_is_exempt_and_staff_all_modules` (`tests/Feature/Part2DeepScanFullCycleTest.php:338`) — অ্যাডমিন নিজস্ব শপ অ্যাক্সেসে `403`।
15. `Tests\Feature\Part2DeepScanFullCycleTest::test_query_count_and_performance_audit_across_core_pages` (`tests/Feature/Part2DeepScanFullCycleTest.php:418`) — `/reports` পেজে **২১৫টি কোয়েরি** (`< 150` সীমা অতিক্রম; `/settings` পাস)।
16. `Tests\Feature\Part2SellerFullE2eTest::test_flows_1_to_5_registration_custom_pack_approval_lock_wizard_themes_and_post_store_edit` (`tests/Feature/Part2SellerFullE2eTest.php:239`) — অ্যারেতে `'edit'` কী অনুপস্থিত।
17. `Tests\Feature\Part2SellerFullE2eTest::test_flows_19_and_20_security_isolation_staff_permissions_and_all_seller_pages` (`tests/Feature/Part2SellerFullE2eTest.php:913`) — সেলার পেজ সংখ্যা `68` বনাম প্রত্যাশিত `>= 69`।
18. `Tests\Feature\Round3FixBatchTest::test_module_placeholders_are_forbidden_without_any_ticks` (`tests/Feature/Round3FixBatchTest.php:150`) — পুরোনো প্লেসহোল্ডার রুটে `404` বনাম `403`।
19. `Tests\Feature\Round3FixBatchTest::test_module_placeholder_opens_for_its_own_view_tick_only` (`tests/Feature/Round3FixBatchTest.php:158`) — `302` বনাম `200`।
20. `Tests\Feature\Round3FixBatchTest::test_ads_placeholder_opens_for_the_ads_tick` (`tests/Feature/Round3FixBatchTest.php:176`) — `/module/ads` সরানো হয়েছে (`404` বনাম `200`)।
21. `Tests\Feature\Round3FixBatchTest::test_module_placeholders_open_for_the_owner` (`tests/Feature/Round3FixBatchTest.php:183`) — `302` বনাম `200`।
22. `Tests\Feature\SettingsCrudTest::test_business_merchant_menu_sources_and_isolation` (`tests/Feature/SettingsCrudTest.php:51`) — সেশনে `success` কী অনুপস্থিত।
23. `Tests\Feature\SettingsCrudTest::test_admin_own_shop_view_as_and_zero_points` (`tests/Feature/SettingsCrudTest.php:304`) — অ্যাডমিন নিজস্ব শপ অ্যাসারশন `false`।
24. `Tests\Feature\SettingsRefactorStep1And2Test::test_seller_can_save_tiktok_ad_and_sms_gateway_from_connect_accounts_tabs` (`tests/Feature/SettingsRefactorStep1And2Test.php:140`) — `m2.marketing_sms.rate` `0` বনাম `1.75`।
25. `Tests\Feature\SimQaCodSettingsTest::test_admin_customer_dues_is_his_own_shop_only_and_never_leaks_sellers` (`tests/Feature/SimQaCodSettingsTest.php:120`) — `403` বনাম `200`।
26. `Tests\Feature\StorefrontCrudPartBTest::test_connect_page_renders_own_state_and_admin_own_shop` (`tests/Feature/StorefrontCrudPartBTest.php:120`) — `403` বনাম `200`।
27. `Tests\Feature\TikTokStep1BugFixesTest::test_1_3_zero_zernio_string_in_seller_html_inertia_props_and_error_messages` (`tests/Feature/TikTokStep1BugFixesTest.php:232`) — লোকাল `SIMULATION_MODE=true`-তে সেলার প্রপে `zernio`।
28. `Tests\Feature\TikTokSteps4To6Test::test_step5_tiktok_setup_guide_check_links_admin_switch_and_disconnect` (`tests/Feature/TikTokSteps4To6Test.php:270`) — লোকাল `SIMULATION_MODE=true`-তে সেলার প্রপে `zernio`।
29. `Tests\Feature\Wave0CharacterizationTest::test_no_seller_facing_inertia_props_contain_zernio_case_insensitive` (`tests/Feature/Wave0CharacterizationTest.php:503`) — লোকাল `SIMULATION_MODE=true`-তে সেলার প্রপে `zernio`।
30. `Tests\Feature\WhatsAppStep8And9SecurityTest::test_step8_setup_guides_render_for_all_three_contexts_with_config_links_and_zero_secrets` (`tests/Feature/WhatsAppStep8And9SecurityTest.php:137`) — লোকাল `SIMULATION_MODE=true`-তে সেলার প্রপে `zernio`।

**এরর (১টি):**
- `E1.` `Tests\Feature\WebPushTest::test_push_keys_command_sets_once_and_never_overwrites` (`tests/Feature/WebPushTest.php:118`) — `Unable to create the key` (`ECKey.php:160`, Windows OpenSSL পরিবেশজনিত)।

---

## ৩. বিশেষ বিশ্লেষণ (ধাপ ০-ক): `Module10AdsCustomersTest:259` (`7 === 1`) — পুরোনো অ্যাসারশন নাকি আসল বাগ?

- **উত্তর:** এটি **আংশিক আসল আচরণগত সমস্যা (P2/পোলিশ)**, শুধু পুরোনো টেস্ট নয়।
- **কোড প্রমাণ:**
  1. `tests/Feature/Module10AdsCustomersTest.php:154-200`-এ ২টি অর্ডার (`o1` Created -> Shipped -> Delivered; `o2` Created -> Shipped -> Delivered -> Returned) এবং শেষে ১টি ম্যানুয়াল `SmsLog::create(..., status='sent', cost=1.00)` তৈরি করা হয়।
  2. `app/Services/SmsService.php:362-366` (`dispatch()`): নতুন শপের ডিফল্ট SMS মোড `'demo'` (`$cfg['mode'] !== 'live'`)। মোড `'live'` না হলে `dispatch()` কোনো আসল SMS না পাঠিয়েই `['ok' => true]` রিটার্ন করে!
  3. ফলে অর্ডারের ৬টি স্ট্যাটাস অটোমেশন ইভেন্টে (২ অর্ডার x ৩ ধাপ) `cost = 0` কিন্তু `status = 'sent'` দিয়ে ৬টি সিমুলেটেড `SmsLog` তৈরি হয় (`৬ + ১ = ৭`)।
  4. লাইন `253` (`report.sms_cost === 1.0`) পাস করলেও লাইন `259` (`smsSummary.sent === 1`) `7` পেয়ে ব্যর্থ হয়।
- **প্রোডাকশন ঝুঁকি:** নতুন প্রোডাকশন সেলার নিজের SMS গেটওয়ে কনফিগার না করলেও কাস্টমার রিপোর্টে ভুয়া `SMS Sent` সংখ্যা বাড়তে পারে (যদিও `cost = 0`, টাকা কাটে না)। পাইলট লঞ্চের পর `mode === 'demo'` হলে প্রোডাকশনে অটোমেশন SMS লগ বন্ধ করার সুপারিশ করছি (এখন অনুমতি ছাড়া বদলানো হয়নি)।

---

## ৪. বিশেষ যাচাই (ধাপ ০-খ): ৬টি `zernio` টেস্ট `APP_ENV=testing` ও `SIMULATION_MODE=false`-এ

- **কমান্ড:** `APP_ENV=testing SIMULATION_MODE=false php vendor/bin/phpunit --filter="...৬টি টেস্ট..."`
- **ফলাফল (সব ৬টি `"zernio"` অ্যাসারশন পাস):**
  - `Module7MessagesTest::test_q6_new_001_seller_html_and_translations_never_leak_zernio` — **PASS**
  - `TikTokStep1BugFixesTest::test_1_3_zero_zernio_string_in_seller_html_inertia_props_and_error_messages` — **PASS**
  - `Wave0CharacterizationTest::test_no_seller_facing_inertia_props_contain_zernio_case_insensitive` — **PASS**
  - `Module4PosTest:285` (`zernio` অ্যাসারশন) — **PASS** (পরে লাইন `290`-এ পুরোনো অ্যাডমিন সরাসরি `/pos` অ্যাক্সেসে `403` পায় — প্রোডাকশন লকডাউনের প্রত্যাশিত ফল)
  - `TikTokSteps4To6Test:270` (`zernio` অ্যাসারশন) — **PASS** (লাইন `268`-এ অ্যাডমিন সরাসরি সেলার রুটে `403`)
  - `WhatsAppStep8And9SecurityTest:137` (`zernio` অ্যাসারশন) — **PASS** (লাইন `114`-এ অ্যাডমিন সরাসরি সেলার রুটে `403`)
- **অতিরিক্ত:** `--filter="Zernio"` চালিয়ে ৩৭/৩৭ টেস্ট (`426` অ্যাসারশন) পাস।

---

## ৫. হটফিক্স ব্যাচ ও Symfony 7.4.27 আপডেটের আগে-পরে পূর্ণ তুলনা

| মেট্রিক | আগে (বেসলাইন `bcc20a8`, PHP 8.3) | পরে (লোকাল PHP 8.3, `2c40492`) | পরে (সিমুলেশন PHP 8.4.29, `2c40492`) |
|---|---:|---:|---:|
| মোট টেস্ট | ১,৫৩৬ | **১,৫৪০** (+৪ নতুন টেস্ট) | **১,৫৪০** (`846 + 694`) |
| পাস | ১,৫০৫ | **১,৫০৯** (+৪) | **১,৫১১** (`ext-zip` ও `WebPush` Linux OpenSSL পাস) |
| পূর্ব-বিদ্যমান ফেইল | ৩০ | **৩০** (হুবহু একই তালিকা, ০ নতুন ফেইল) | **২৯** (`APP_URL=http://localhost`-এ; সিমুলেশন `.env`-এর `APP_URL=https://simulation.scalenowbd.com` ছাড়া ০ নতুন ফেইল) |
| এরর | ১ (`WebPushTest` Windows OpenSSL) | **১** (একই Windows OpenSSL) | **০** (`WebPushTest` PHP 8.4 Linux-এ পাস!) |
| Composer Security Advisories | ৩৯ (০ CRIT, **১০ HIGH**, ২২ MED, ৭ LOW) | **১৮** (০ CRIT, **২ HIGH** শুধু ঐচ্ছিক `web-token/jwt-library`, ১১ MED, ৫ LOW) | **১৮** (সব ৮টি Symfony HIGH অপসারিত) |

### `composer.lock` পার্থক্য ও রোলব্যাক কমান্ড (`141d5a7`)
- আপডেটকৃত ৭ প্যাকেজ (কোনো মেজর ভার্সন জাম্প নয়, Symfony 7.4 LTS-এর ভেতরেই):
  - `symfony/http-foundation`: `v7.4.23 -> v7.4.27`
  - `symfony/http-kernel`: `v7.4.23 -> v7.4.27`
  - `symfony/mime`: `v7.4.22 -> v7.4.27`
  - `symfony/error-handler`: `v7.4.22 -> v7.4.27`
  - `symfony/var-dumper`: `v7.4.22 -> v7.4.26`
  - `symfony/polyfill-mbstring`: `v1.43.3 -> v1.44.1`
  - `symfony/polyfill-php83`: `v1.43.0 -> v1.44.1`
- **রোলব্যাক কমান্ড (প্রয়োজনে):**
  ```bash
  git checkout 141d5a7~1 -- composer.lock && composer install --no-dev --optimize-autoloader
  ```

