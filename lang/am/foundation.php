<?php

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| Foundation strings — Amharic (Doc 01 FR-09, §14; AC-06)
|------------------------------------------------------------------------------
|
| ⚠ NOT YET REVIEWED BY A NATIVE SPEAKER.
|
| These translations are machine-authored. AC-06 proves what it can prove
| mechanically — that every foundation key resolves in Amharic with zero key
| leakage and zero missing-translation telemetry — and that is genuinely worth
| proving, because a missing key renders as `foundation.tenant.banner.suspended`
| on an operator's screen.
|
| What AC-06 CANNOT prove is that the Amharic is good. Tone, register, and the
| specific vocabulary an Ethiopian betting operator's players expect are a
| native-speaker judgement. A standing pre-launch item is recorded in
| docs/BUILD-STATUS.md: no real operator sees these strings until a native speaker
| has reviewed them.
|
*/

return [
    'tenant' => [
        'banner' => [
            'provisioning' => 'ይህ የሥራ ቦታ በማዘጋጀት ላይ ነው። አንዳንድ ገጽታዎች እስካሁን አይገኙም።',
            'suspended' => 'ይህ የሥራ ቦታ ታግዷል። የሚመጡ መልእክቶች እየተቀበሉና እየተቀመጡ ናቸው፣ ነገር ግን ምላሽ መላክ አይቻልም። እባክዎ የመለያ አስተዳዳሪዎን ያግኙ።',
            'archived' => 'ይህ የሥራ ቦታ በማህደር ተቀምጧል፤ ከዚህ በኋላ መቀየር አይቻልም።',
            'active' => '',
        ],
        'state_name' => [
            'provisioning' => 'በዝግጅት ላይ',
            'active' => 'ንቁ',
            'suspended' => 'የታገደ',
            'archived' => 'በማህደር የተቀመጠ',
        ],
        'state_forbidden' => 'ይህ የሥራ ቦታ :state ነው፤ ስለዚህ ይህ ተግባር አይገኝም።',
    ],

    'error' => [
        'identity_already_linked' => 'መለያው አስቀድሞ ተያይዟል',
        'media_not_servable' => 'ሚዲያው ሊቀርብ አይችልም',
        'kb_lock_held' => 'ሌላ ሰው ይህን ጽሑፍ እያረመ ነው',
        'kb_save_conflict' => 'ከመጨረሻው ማስቀመጥዎ በኋላ ጽሑፉ ተቀይሯል',
        'kb_category_has_articles' => 'ምድቡ አሁንም ጽሑፎችን ይዟል',
        'routing_refused' => 'የመስመር አሠራሩ ተከልክሏል',
        'telegram_unavailable' => 'ቴሌግራም ጥያቄውን አልተቀበለም',
        'telegram_save_conflict' => 'ሌላ ሰው ይህን በዚህ መካከል ቀይሮታል',
        // Doc 16 FR-12, FS-03
        'feature_disabled' => 'ይህ ክፍል ጠፍቷል',
        'feature_disabled_detail' => ':module ለዚህ የሥራ ቦታ ጠፍቷል። ምንም አልተሰረዘም፤ ሲበራ እንደገና ይሠራል።',
        'configuration_refused' => 'ለውጡ አልተደረገም',
        'switches_unavailable' => 'ማብሪያዎቹን አሁን መቀየር አይቻልም',
        'mail_unavailable' => 'ኢሜይሉን መላክ አልተቻለም',
        'quota_exceeded' => 'የአጠቃቀም ገደብ ተደርሷል',
        'tenant_state_forbidden' => 'ለዚህ የሥራ ቦታ አይገኝም',
        'unregistered_setting' => 'ያልታወቀ ማስተካከያ',
        'setting_write_conflict' => 'ሌላ ሰው ከእርስዎ በፊት ቀይሮታል',
        'invalid_pagination' => 'ልክ ያልሆነ የገጽ ጥያቄ',
        'validation_failed' => 'የተወሰኑ ዝርዝሮች ማስተካከል ያስፈልጋቸዋል',
        // Doc 02 SEC-06: refused because the request arrived over cleartext.
        'invalid_credentials' => 'መግባት አልተሳካም',
        'rate_limited' => 'በጣም ብዙ ሙከራዎች',
        'insecure_transport' => 'ደህንነቱ የተጠበቀ ግንኙነት ያስፈልጋል',
        'insecure_transport_detail' => 'ይህ አገልግሎት የሚገኘው በተመሰጠረ ግንኙነት ብቻ ነው። https ተጠቅመው እንደገና ይገናኙ።',
        // Doc 02 FR-20: the bearer surface's closed code set (step-9 ruling).
        'invalid_token' => 'ልክ ያልሆነ የኤፒአይ ቶከን',
        'token_expired' => 'የኤፒአይ ቶከን ጊዜው አልፏል',
        'insufficient_scope' => 'የጎደለ ፈቃድ',
        'forbidden' => 'አልተፈቀደም',
        // Doc 02 FR-21/AC-06: widget session refused — origin or ancestor off-list.
        'origin_not_allowed' => 'ይህ ድረ-ገጽ ይህን የውይይት መስኮት መጠቀም አይችልም',
        // Doc 02 FR-23/FR-24/AC-07: webhook second-credential refusal.
        'webhook_rejected' => 'የዌብሁክ ጥያቄ ውድቅ ተደርጓል',
        // Doc 04 FS-05: re-drive attempted on an item that is no longer parked.
        'view_filters_invalid' => 'የእይታ ማጣሪያዎች አልታወቁም',
        'read_only_view' => 'የተጋሩ እይታዎች ለንባብ ብቻ ናቸው',
        'view_not_found' => 'እይታው አልተገኘም',
        'resource_not_found' => 'አልተገኘም',
        'reopen_confirmation_required' => 'ቲኬቱ ተፈትቷል — እንደገና ለመክፈትና ለመላክ ያረጋግጡ',
        'transition_rejected' => 'የሁኔታ ለውጡ ተከልክሏል',
        'conversation_blocked' => 'ይህ ውይይት መልሶችን መቀበል አይችልም',
        'queued_send_owner_mismatch' => 'ይህ በመጠባበቅ ላይ ያለ መልእክት የሌላ ሰው ነው — አልተላከም',
        'file_refused' => 'ይህን ፋይል መላክ አይቻልም',
        'file_gone' => 'ከዚህ መልስ ፋይሎች አንዱ አሁን የለም — ምንም አልተላከም። ፋይሉን እንደገና ያክሉ',
        'revision_refused' => 'የተላከው መልእክት አልተቀየረም',
        'idempotency_key_reused' => 'ይህ መላኪያ አስቀድሞ ለሌላ መልእክት ጥቅም ላይ ውሏል — ምንም አልተላከም',
        'transition_not_applied' => 'የሁኔታ ለውጡ አልተተገበረም',
        'dead_letter_not_parked' => 'አስቀድሞ እንደገና ተልኳል',
        'dead_letter_line_closed' => 'የድጋፍ አካውንቱ አልተገናኘም',
        'message_not_failed' => 'ይህ ያልተላከ መልእክት አይደለም',
        'already_claimed' => 'ሌላ ሰው ይህን ቲኬት ቀድሞ ወስዷል',
        'emergency_read_only' => 'የንባብ-ብቻ ሁነታ በርቷል',
        'operation_refused' => 'ይህ እርምጃ ለዚህ ትኬት አይገኝም።',
        'open_ticket_exists' => 'ይህ ውይይት ክፍት ትኬት አለው',
        'blank_variable' => 'በመልሱ ውስጥ ያልተሞላ ቦታ አለ — ምንም አልተላከም',
    ],

    // FS-03፦ የአደጋ ጊዜ የንባብ-ብቻ ሁነታ።
    'read_only' => [
        'banner' => 'የንባብ-ብቻ ሁነታ። ሁሉንም ማንበብ ይችላሉ፤ ነገር ግን አሁን ከዚህ ምንም መቀየር ወይም መላክ አይቻልም። AIን ማቆም፣ ሁሉንም መልእክቶች ማቆየትና የSMS ስርጭትን መሰረዝ ብቻ ይሠራሉ። ከደንበኞች የሚመጡ መልእክቶች አሁንም ይደርሳሉ፤ ይቀመጣሉም።',
        'refused' => 'አንድ ችግር እየተጣራ ስለሆነ የሥራ ቦታው በንባብ-ብቻ ሁነታ ላይ ነው። ምንም አልተቀየረም። ቆይተው እንደገና ይሞክሩ።',
    ],

    // የመድረኩ ባለቤት ትእዛዞች (docs/DEPLOY-LARAVEL-CLOUD.md)።
    'command' => [
        'unknown_company' => 'ምንም አልተሠራም። «:company» የሚባል ኩባንያ የለም። አጭር መለያውን ይስጡ፤ ለምሳሌ best-bets።',
        'ask_reason' => 'ለምን? ምክንያቱ በኦዲት መዝገብ ላይ ይጻፋል',
        'reason_missing' => 'ምንም አልተሠራም። ምክንያቱን በ--reason="..." ይግለጹ። በኦዲት መዝገብ ላይ ይጻፋል።',
        'ask_name' => 'ለማረጋገጥ የኩባንያውን ስም «:name» ይጻፉ',
        'name_differs' => 'ምንም አልተሠራም። ለማረጋገጥ ትክክለኛውን የኩባንያ ስም ይጨምሩ፦ --confirm-name=":name"።',
        'not_from_here' => 'ምንም አልተሠራም። የ«:name» ሁኔታ አሁን «:state» ነው፤ ከዚህ ሁኔታ ይህን እርምጃ መውሰድ አይቻልም።',
        'read_only_usage' => 'ምንም አልተሠራም። on ወይም off ይጻፉ፤ ከዚያ አንድ ኩባንያ ወይም --all ይስጡ። ምሳሌ፦ tenant:read-only on best-bets --reason="..."',
        'read_only_failed' => '«:name» ሊቀየር አልቻለም። ዝርዝሩ በምዝግብ ማስታወሻው ውስጥ አለ። ያንኑ ትእዛዝ እንደገና ያሂዱ።',
        'read_only_now' => [
            'on' => '«:name» በንባብ-ብቻ ሁነታ ላይ ነው። ሠራተኞች ማንበብ ይችላሉ፤ ምንም መቀየር አይቻልም። ከደንበኞች የሚመጡ መልእክቶች አሁንም ይደርሳሉ።',
            'off' => '«:name» እንደገና እንደተለመደው ይሠራል።',
        ],
        'read_only_already' => [
            'on' => '«:name» አስቀድሞ በንባብ-ብቻ ሁነታ ላይ ነበር። ምንም አልተቀየረም።',
            'off' => '«:name» በንባብ-ብቻ ሁነታ ላይ አልነበረም። ምንም አልተቀየረም።',
        ],
        'already' => [
            'active' => '«:name» አስቀድሞ ንቁ ነው። ምንም አልተቀየረም።',
            'suspended' => '«:name» አስቀድሞ ታግዷል። ምንም አልተቀየረም።',
            'archived' => '«:name» አስቀድሞ በማህደር ተቀምጧል። ምንም አልተቀየረም።',
        ],
        'done' => [
            'active' => '«:name» እንደገና ንቁ ነው። ሠራተኞች መግባት ይችላሉ፤ ሲጠብቁ የነበሩ መልእክቶችም አሁን ይላካሉ።',
            'suspended' => '«:name» ታግዷል። ሠራተኞች ወጥተዋል፤ ምንም አይላክም። ከደንበኞች የሚመጡ መልእክቶች አሁንም ይደርሳሉ፤ ለ:days ቀናት ሙሉ በሙሉ ይቀመጣሉ፤ ከዚያ በኋላ ቁጥራቸው ብቻ ይያዛል።',
            'archived' => '«:name» በማህደር ተቀምጧል። ቁልፎቹ ተሰርዘዋል፤ ቻናሎቹ ከእንግዲህ አይመልሱም፤ መመለስም አይቻልም።',
        ],
    ],

    'provisioning' => [
        'step' => [
            'tenant_record' => 'የሥራ ቦታ በመፍጠር ላይ',
            'default_settings' => 'ነባሪ ማስተካከያዎችን በመተግበር ላይ',
            'default_roles' => 'ሚናዎችን በማዘጋጀት ላይ',
            'organization' => 'ክፍሎችንና ወረፋዎችን በማዘጋጀት ላይ',
            'sla_policy' => 'የአገልግሎት ዒላማዎችን በመተግበር ላይ',
            'business_hours' => 'የሥራ ሰዓቶችን በማዘጋጀት ላይ',
            'knowledge_base' => 'የእውቀት ማከማቻውን በማዘጋጀት ላይ',
        ],
        'failed' => 'ማዘጋጀቱ በዚህ ደረጃ መጠናቀቅ አልቻለም። ማጣቀሻ: :error_ref',
    ],

    'feature' => [
        'emergency_read_only' => 'የአደጋ ጊዜ ንባብ-ብቻ ሁነታ',
    ],
];
