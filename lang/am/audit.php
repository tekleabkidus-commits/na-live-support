<?php

declare(strict_types=1);

/*
| Doc 17፦ see lang/en/audit.php. Written by the build; a native reader still has to review it.
*/

return [
    'erased_customer' => 'የተሰረዘ ደንበኛ',

    'nav' => ['audit' => 'የኦዲት መዝገብ', 'privacy' => 'የግላዊነት ጥያቄዎች'],

    'shell' => [
        'nav_backoffice' => 'የኋላ ቢሮ', 'nav_organization' => 'ድርጅት', 'nav_people' => 'ሰዎች እና ሚናዎች', 'nav_channels' => 'ቻናሎች',
        'nav_kb' => 'የእውቀት ማዕከል', 'nav_workflow' => 'የስራ ፍሰት', 'nav_widgets' => 'የድር ውይይት መግብር', 'nav_sms_channel' => 'SMS', 'nav_sms_settings' => 'የSMS ቅንብሮች',
        'title' => 'የኦዲት መዝገብ', 'subtitle' => 'በዚህ ሥርዓት ምን እንደተደረገ፣ በማን እና ለምን።', 'sections' => 'የኦዲት መዝገብ ክፍሎች',
        'tab_log' => 'ምዝገባዎች', 'tab_investigations' => 'ምርመራዎች', 'tab_holds' => 'ሕጋዊ እገዳዎች', 'tab_exports' => 'ወደ ውጭ የተላኩ', 'tab_integrity' => 'ትክክለኛነት',
        'break_title' => 'የ:day የኦዲት መዝገብ ከማኅተሙ ጋር አይዛመድም።',
        'break_more' => ':count ቀናት ከማኅተማቸው ጋር አይዛመዱም። የቅርቡ :day ነው።',
        'break_body' => 'የዚያ ቀን ምዝገባ ከዚህ ሥርዓት ውጭ ተቀይሮ ሊሆን ይችላል። ምንም አያስተካክሉ። "audit-mismatch" የሚለውን መመሪያ ይከተሉ፦ መጀመሪያ ከመጠባበቂያ ቅጂ እና ከውጭው መልሕቅ ጋር ያወዳድሩ።',
        'break_link' => 'ቀናቱን አሳይ',
        'small_screen' => 'ይህ ገጽ ሰፊ ማያ ገጽ ይፈልጋል። እዚህ ማንበብ ይችላሉ፤ ማጣሪያዎች እና ሠንጠረዦች ግን ከታብሌት ጀምሮ በተሻለ ይሰራሉ።',
    ],

    'common' => [
        'loading' => 'በመጫን ላይ…', 'error' => 'ይህን መጫን አልተቻለም። የሚያዩት የቆየ ሊሆን ይችላል።', 'retry' => 'እንደገና ሞክር', 'cancel' => 'ተወው', 'close' => 'ዝጋ', 'save' => 'አስቀምጥ',
        'more' => 'ተጨማሪ ጫን', 'copy' => 'ቅዳ', 'copied' => 'ተቀድቷል', 'required' => 'የግድ', 'none' => 'ምንም', 'utc' => ':time UTC', 'reference' => 'ማጣቀሻ :id',
        'denied' => 'ከእንግዲህ ለዚህ ፈቃድ የለዎትም።', 'invalid' => 'ምልክት የተደረገባቸውን መስኮች ይፈትሹ።',
        'reason' => 'ምክንያት', 'reason_hint' => 'ቢያንስ 5 ፊደላት። የኦዲት መዝገቡ አካል ይሆናል፤ በኋላ መቀየር አይቻልም።',
        'high' => 'ከፍተኛ ክትትል', 'high_hint' => 'ጥንቃቄ የሚፈልግ ድርጊት። የኦዲት ፈቃድ ያላቸው ሰዎች ብቻ ያዩታል።',
        'masked_hint' => 'የግል መረጃ ስለሆነ ተደብቋል። መዝገቡ የሚይዘው መቀየሩን ብቻ ነው።',
        'sealed' => 'ታትሟል', 'pending' => 'ገና አልታተመም', 'mismatch' => 'ከማኅተሙ ጋር አይዛመድም',
        'old' => 'በፊት', 'new' => 'በኋላ', 'empty_value' => 'ባዶ', 'kept' => ':count ያልተቀየሩ', 'not_recorded' => 'አልተመዘገበም',
        'id' => 'ምዝገባ', 'open_object' => 'ክፈት',
    ],

    'actor' => [
        'staff' => 'ሠራተኛ', 'system' => 'ሥርዓቱ', 'ai' => 'AI', 'api_key' => 'የአገልግሎት መለያ', 'customer' => 'ደንበኛ', 'platform_admin' => 'የመድረኩ አስተዳዳሪ',
        'for' => 'ለ:name', 'unknown' => 'ያልታወቀ',
    ],

    'module' => [
        'ai' => 'AI', 'audit' => 'የኦዲት መዝገብ', 'auth' => 'መግቢያ', 'automation' => 'ራስ-ሰር ሥራ', 'conversation' => 'ውይይቶች', 'customer' => 'ደንበኞች',
        'forms' => 'ቅጾች፣ መስኮች እና ዳሰሳዎች', 'inbox' => 'የገቢ ሳጥን', 'kb' => 'የእውቀት ማዕከል', 'macro' => 'ማክሮዎች', 'org' => 'ድርጅት', 'privacy' => 'የግላዊነት ጥያቄዎች',
        'rbac' => 'ሚናዎች እና ፈቃዶች', 'routing' => 'ምደባ', 'settings' => 'ቅንብሮች', 'sla' => 'SLA', 'sms' => 'SMS', 'telegram' => 'ቴሌግራም', 'ticket' => 'ትኬቶች', 'widget' => 'የድር ውይይት መግብር',
        'branding' => 'መልክ እና ኢሜይሎች', 'languages' => 'ቋንቋዎች እና ጽሑፎች', 'reports' => 'ሪፖርቶች እና ቀጥታ ክትትል',
    ],

    'object' => [
        'customer' => 'ደንበኛ', 'ticket' => 'ትኬት', 'conversation' => 'ውይይት', 'message' => 'መልእክት', 'message_dead_letter' => 'ያልደረሰ መልእክት',
        'user' => 'ሠራተኛ', 'role' => 'ሚና', 'permission_grant' => 'የፈቃድ ለውጥ', 'personal_access_token' => 'የAPI ቶክን', 'department' => 'ክፍል', 'team' => 'ቡድን', 'queue' => 'ወረፋ',
        'kb_article' => 'ጽሑፍ', 'kb_article_variant' => 'የጽሑፍ ትርጉም', 'kb_article_version' => 'የጽሑፍ ዕትም', 'kb_category' => 'የጽሑፍ ምድብ', 'kb_feedback' => 'የጽሑፍ አስተያየት', 'kb_review_comment' => 'የግምገማ አስተያየት',
        'automation_rule' => 'የራስ-ሰር ደንብ', 'automation_keyword_set' => 'የቁልፍ ቃላት ስብስብ', 'automation_webhook_destination' => 'የዌብሁክ መድረሻ', 'sla_policy' => 'የSLA ፖሊሲ', 'calendar' => 'የሥራ ሰዓት',
        'form' => 'ቅጽ', 'field_definition' => 'መስክ', 'macro' => 'ማክሮ', 'widget' => 'የድር ውይይት መግብር', 'inbox_saved_view' => 'የተቀመጠ እይታ', 'ticket_bulk_job' => 'የጅምላ ድርጊት',
        'sms_template' => 'የSMS አብነት', 'sms_gateway' => 'የSMS መተላለፊያ', 'sms_route' => 'የSMS መስመር', 'sms_broadcast' => 'የSMS ስርጭት', 'sms_message' => 'SMS', 'sms_optout' => 'ከSMS መውጣት',
        'telegram_bot' => 'የቴሌግራም ቦት', 'telegram_business_connection' => 'የቴሌግራም ቢዝነስ ግንኙነት', 'ai_config_version' => 'የAI ውቅር',
        'tenant' => 'ኩባንያ', 'tenant_key' => 'የምስጠራ ቁልፍ', 'tenant_setting' => 'ቅንብር', 'partition' => 'የማህደር ወር',
        'audit_entry' => 'የኦዲት ምዝገባ', 'audit_export' => 'የኦዲት ቅጂ', 'audit_hold' => 'ሕጋዊ እገዳ', 'audit_investigation' => 'ምርመራ', 'audit_verification' => 'የትክክለኛነት ፍተሻ',
        'erasure_request' => 'የመሰረዝ ጥያቄ', 'subject_export' => 'የደንበኛ መረጃ ቅጂ',
        'message_upload' => 'የተጫነ ፋይል', 'inbox_selection_token' => 'የተመረጡ ትኬቶች', 'channel' => 'ቻናል', 'ai_kill_switch' => 'የኤአይ ማጥፊያ', 'ref_widget_bundle' => 'የድረ-ገጽ ውይይት ስሪት', 'sms_settings' => 'የኤስኤምኤስ ቅንብሮች',
        'report_dashboard' => 'ዳሽቦርድ', 'report_export' => 'የሪፖርት ፋይል', 'report_schedule' => 'በጊዜ የሚላክ ሪፖርት', 'report_tv_screen' => 'የግድግዳ ማሳያ', 'feature_flag' => 'ሞጁል', 'stop_control' => 'የማቆሚያ ቁልፍ',
        'pending_change' => 'ሁለተኛ ሰው የሚጠብቅ ለውጥ', 'config_transfer' => 'የቅንብሮች ፋይል', 'notification_default' => 'የማሳወቂያ ቅንብር', 'theme' => 'መልክ', 'brand_asset' => 'ሎጎ ወይም ምስል', 'email_template' => 'የኢሜይል ጽሑፍ',
        'sender_domain' => 'የላኪ አድራሻ', 'tenant_language' => 'ቋንቋ', 'translation_override' => 'የራስ አገላለጽ', 'operator_text' => 'ጽሑፍ',
    ],

    'log' => [
        'sub' => 'ማን፣ ምን፣ መቼ እና ለምን እንዳደረገ። ምዝገባዎች ይነበባሉ እንጂ አይቀየሩም።',
        'filters' => 'ማጣሪያዎች', 'clear' => 'ማጣሪያዎችን አጥፋ', 'more_filters' => 'ተጨማሪ ማጣሪያዎች', 'fewer_filters' => 'ጥቂት ማጣሪያዎች',
        'period' => 'ጊዜ', 'any_time' => 'ማንኛውም ጊዜ', 'today' => 'ዛሬ', 'days_7' => 'ያለፉት 7 ቀናት', 'days_30' => 'ያለፉት 30 ቀናት', 'quarter' => 'ይህ ሩብ ዓመት', 'custom' => 'ቀናት ምረጥ',
        'from' => 'ከ', 'to' => 'እስከ', 'utc_days' => 'ቀናቱ እንደ ማኅተሞቹ የUTC ቀናት ናቸው።',
        'action' => 'ድርጊት', 'any_action' => 'ማንኛውም ድርጊት', 'actions_chosen' => ':count ድርጊቶች', 'search_actions' => 'ድርጊቶችን ፈልግ', 'no_actions' => 'ከ":q" ጋር የሚዛመድ ድርጊት የለም።', 'whole_module' => 'ሁሉም የ:module',
        'who' => 'ማን', 'anyone' => 'ማንኛውም ሰው', 'search_people' => 'በስም ፈልግ', 'no_people' => 'በዚያ ስም ማንም የለም።',
        'actor_type' => 'የአድራጊው ዓይነት', 'any' => 'ማንኛውም',
        'object_type' => 'የነገሩ ዓይነት', 'object' => 'የነገሩ መለያ ወይም ስም', 'object_hint' => 'ለምሳሌ #1042፣ ወይም የቀዱት መለያ።',
        'visibility' => 'ክትትል', 'only_high' => 'ከፍተኛ ክትትል ብቻ', 'only_standard' => 'መደበኛ ብቻ',
        'ip' => 'የIP አድራሻ', 'has_reason' => 'ምክንያት ያለው', 'yes' => 'አዎ', 'no' => 'አይ', 'trace' => 'የዱካ መለያ',
        'count' => ':count ምዝገባዎች', 'count_one' => '1 ምዝገባ', 'count_capped' => ':count+ ምዝገባዎች',
        'save' => 'እንደ ምርመራ አስቀምጥ', 'export' => 'ወደ ውጭ ላክ', 'opened' => 'ምርመራ፦ :name',
        'time' => 'ሰዓት', 'actor' => 'ማን', 'what' => 'ድርጊት', 'where' => 'ነገር', 'change' => 'ለውጥ', 'expand' => 'የዚህን ምዝገባ ዝርዝር አሳይ', 'collapse' => 'የዚህን ምዝገባ ዝርዝር ደብቅ',
        'changes_more' => ':first እና ሌሎች :count',
        'empty' => 'እስካሁን ምዝገባ የለም።', 'empty_hint' => 'ሠራተኞች፣ ሥርዓቱ ወይም AI የሚያደርጉት እያንዳንዱ ለውጥ እዚህ ይታያል።',
        'no_match' => 'ከእነዚህ ማጣሪያዎች ጋር የሚዛመድ ምዝገባ የለም።', 'no_match_hint' => 'አንድ ማጣሪያ ያንሱ ወይም ረዘም ያለ ጊዜ ይምረጡ።',
        'table' => 'የኦዲት ምዝገባዎች፣ አዲሱ መጀመሪያ', 'details' => 'ዝርዝር', 'metadata' => 'ቴክኒካዊ ዝርዝር', 'related' => 'በተጨማሪ ስለ',
        'action_key' => 'የድርጊት ቁልፍ', 'browser' => 'አሳሽ', 'open_trace' => 'ከተመሳሳይ ጥያቄ የመጣውን ሁሉ አሳይ',
        'corrects' => 'ቀደም ያለ ምዝገባን ያርማል', 'corrects_link' => 'የሚያርመውን ምዝገባ አሳይ', 'flawed' => 'ይህ ምዝገባ የግድ የሆነ መስክ ሳይኖረው ተጽፏል። እንዳይጠፋ ምልክት ተደርጎበት ተቀምጧል።',
        'expanded' => 'ዝርዝሩ ታይቷል።', 'loaded' => 'ተጨማሪ :count ምዝገባዎች ተጭነዋል።',
        'day_sealed' => 'በ:time ታትሟል · :entries', 'day_adopted' => 'ማኅተሙ ሲጀመር ዘግይቶ ታትሟል', 'day_removed' => ':count በማቆያ ጊዜ ደንብ ተወግደዋል', 'day_pending' => 'ገና አልታተመም። ቀኑ ከUTC እኩለ ሌሊት በኋላ ወዲያው ይታተማል።',
        'day_break' => 'በቦታ :position ከማኅተሙ ጋር አይዛመድም። "audit-mismatch" የሚለውን መመሪያ ይመልከቱ።',
    ],

    'trace' => [
        'title' => 'ከአንድ ጥያቄ የመጣ ሁሉ', 'sub' => 'የቆየው መጀመሪያ። አንድ ጥያቄ ብዙ ነገሮችን ሊነካ ይችላል።',
        'hidden' => 'የዚህ ጥያቄ :count ምዝገባዎች ለእርስዎ አይታዩም።', 'more' => 'የዚህ ጥያቄ ተጨማሪ :count መዝገቦች እዚህ ገጽ ላይ የሉም። ለማየት ማጣሪያዎቹን ይጠቀሙ።', 'hidden_one' => 'የዚህ ጥያቄ 1 ምዝገባ ለእርስዎ አይታይም።', 'empty' => 'ከዚህ ጥያቄ ለእርስዎ የሚታይ ምንም የለም።',
    ],

    'investigations' => [
        'title' => 'ምርመራዎች', 'sub' => 'የተቀመጡ ማጣሪያዎች። የሚቀመጠው ጥያቄው ስለሆነ መልሱ ሁልጊዜ ወቅታዊ ነው።',
        'name' => 'ስም', 'name_hint' => 'ለምሳሌ፦ የኃላፊነት ጨዋታ ለውጦች፣ የመጀመሪያ ሩብ ዓመት', 'shared' => 'የተጋራ', 'personal' => 'ለእኔ ብቻ', 'share_label' => 'የኦዲት መዝገቡን ማንበብ ለሚችሉ ሁሉ አጋራ', 'owner' => 'ባለቤት', 'mine' => 'እርስዎ',
        'filters' => 'ማጣሪያዎች', 'no_filters' => 'ሁሉም ምዝገባዎች', 'new' => ':count አዲስ ምዝገባዎች', 'new_one' => '1 አዲስ ምዝገባ', 'new_capped' => ':count+ አዲስ ምዝገባዎች', 'no_new' => 'ካዩ በኋላ ምንም አዲስ የለም', 'never' => 'ገና አልተከፈተም',
        'open' => 'ክፈት', 'export' => 'ወደ ውጭ ላክ', 'rename' => 'ስም ቀይር', 'share' => 'አጋራ', 'unshare' => 'ማጋራት አቁም', 'delete' => 'ሰርዝ',
        'delete_title' => 'ይህ ምርመራ ይሰረዝ?', 'delete_body' => 'የሚጠፉት የተቀመጡት ማጣሪያዎች ብቻ ናቸው። ምንም የኦዲት ምዝገባ አይነካም።',
        'save_title' => 'እነዚህን ማጣሪያዎች አስቀምጥ', 'empty' => 'እስካሁን ምርመራ የለም።', 'empty_hint' => 'ምዝገባዎቹን ያጣሩ፣ ከዚያ "እንደ ምርመራ አስቀምጥ" የሚለውን ይምረጡ።', 'go' => 'ወደ ምዝገባዎቹ ሂድ', 'saved' => 'እንደ ":name" ተቀምጧል።', 'table' => 'የተቀመጡ ምርመራዎች',
    ],

    'holds' => [
        'title' => 'ሕጋዊ እገዳዎች', 'sub' => 'እገዳ የሚሸፍነው ነገር በማቆያ ጊዜ ደንብ አይወገድም፤ ያለ ጽሑፍ ውሳኔም አይሰረዝም።',
        'active' => 'ንቁ', 'released' => 'የተነሱ', 'create' => 'አዲስ እገዳ', 'scope' => 'ምን ይታገድ',
        'scope_tenant' => 'የዚህ ኩባንያ ሁሉም ነገር', 'scope_actor' => 'አንድ ሰው ያደረገው ሁሉ', 'scope_object' => 'ስለ አንድ ነገር ያለ ሁሉ', 'scope_range' => 'በአንድ ጊዜ ውስጥ ያለ ሁሉ',
        'actor' => 'ሰው', 'object_type' => 'የነገሩ ዓይነት', 'object_id' => 'የነገሩ መለያ', 'object_id_hint' => 'ከመዝገቡ ምዝገባ ይቅዱት።', 'from' => 'የመጀመሪያ ቀን', 'to' => 'የመጨረሻ ቀን', 'days_optional' => 'እገዳውን በጊዜ መገደብም ይችላሉ።',
        'covers' => ':count ምዝገባዎችን ይሸፍናል', 'covers_about' => 'ወደ :count ምዝገባዎች ይሸፍናል', 'count_exactly' => 'በትክክል ቁጠር', 'preview' => 'ይህ እገዳ አሁን የሚሸፍነው', 'grows' => 'የሚዛመዱ አዲስ ምዝገባዎችም ይታገዳሉ።',
        'reason_label' => 'ለምን ይታገዳል?', 'confirm' => 'እገዳ ፍጠር', 'created_by' => 'የፈጠረው፦ :name', 'released_by' => 'ያነሳው፦ :name',
        'release' => 'አንሳ', 'release_title' => 'ይህ እገዳ ይነሳ?', 'release_body' => 'ከዚያ በኋላ ምዝገባዎቹ በቂ ዕድሜ ሲኖራቸው በማቆያ ጊዜ ደንብ ሊወገዱ ይችላሉ፤ መሰረዝም እዚህ አይቆምም።', 'release_reason' => 'ለምን ይነሳል?', 'already_released' => 'ይህ እገዳ አስቀድሞ ተነስቷል።',
        'empty' => 'ንቁ እገዳ የለም።', 'empty_hint' => 'ጠበቃ ወይም ተቆጣጣሪ መረጃ እንዲያቆዩ ሲጠይቅ አንድ ይፍጠሩ።', 'empty_released' => 'የተነሳ እገዳ የለም።', 'table' => 'ሕጋዊ እገዳዎች', 'since' => 'ከ', 'period' => 'ከ:from እስከ :to', 'created' => 'እገዳው ንቁ ነው።', 'was_released' => 'እገዳው ተነስቷል።',
    ],

    'exports' => [
        'title' => 'ወደ ውጭ የተላኩ', 'sub' => 'እያንዳንዱ ቅጂ የውሃ ምልክት፣ የተጠየቀው እና የእያንዳንዱ ፋይል SHA-256 ያለው zip ነው። መጠየቅ፣ መዘጋጀት እና ማውረድ በመዝገቡ ይመዘገባሉ።',
        'create' => 'አዲስ ቅጂ', 'source' => 'ምን ይላክ', 'filters' => 'ከማጣሪያዎቹ ጋር የሚዛመዱ ምዝገባዎች', 'investigation' => 'ምርመራ', 'object' => 'የአንድ ነገር ታሪክ', 'verification' => 'የትክክለኛነት ሪፖርት ብቻ',
        'format' => 'ፋይሎች', 'csv' => 'CSV፣ ሁሉም ምዝገባዎች', 'pdf' => 'ለማንበብ PDF፣ የመጀመሪያዎቹ :count ምዝገባዎች', 'with_verification' => 'የተፈረመውን የትክክለኛነት ሪፖርት ጨምር', 'start' => 'ጀምር',
        'status' => 'ሁኔታ', 'queued' => 'በመጠባበቅ ላይ', 'running' => 'በመዘጋጀት ላይ', 'ready' => 'ዝግጁ', 'failed' => 'አልተሳካም', 'expired' => 'ጊዜው አልፏል',
        'ready_until' => 'እስከ :time ማውረድ ይቻላል', 'download' => 'አውርድ', 'only_owner' => 'ማውረድ የሚችለው :name ብቻ ነው', 'entries' => ':count ምዝገባዎች', 'manifest' => 'የዝርዝሩ ማረጋገጫ ቁጥር',
        'failed_hint' => 'አልተጠናቀቀም። ማጣቀሻ :reference', 'no_permission' => 'የጠየቀው ሰው ከእንግዲህ ፈቃድ የለውም።', 'again' => 'እንደገና ሞክር', 'expired_hint' => 'ፋይሉ የለም። ከፈለጉ እንደገና ይላኩ።',
        'empty' => 'እስካሁን ምንም የለም።', 'by' => 'የጠየቀው', 'when' => 'የተጠየቀበት', 'table' => 'የኦዲት መዝገብ ቅጂዎች', 'started' => 'ዝግጅቱ ተጀምሯል። ሲጨርስ እዚህ ይታያል።', 'all' => 'ሁሉም ምዝገባዎች',
    ],

    'export' => [
        'title' => 'የኦዲት መዝገብ ቅጂ', 'watermark' => 'በ:name በ:at የተላከ። ቅጂ :id። ሚስጥራዊ።', 'parameters' => 'የተጠየቀው', 'verification' => 'የትክክለኛነት ሪፖርት', 'entries' => 'ምዝገባዎች (:count)',
        'cut' => 'ይህ ሰነድ ከ:count ምዝገባዎች የመጀመሪያዎቹን :shown ያሳያል። የCSV ፋይሉ ሁሉንም ይዟል።',
        'columns' => ['time' => 'ሰዓት (UTC)', 'actor' => 'ማን', 'action' => 'ድርጊት', 'object' => 'ነገር', 'change' => 'ለውጥ', 'reason' => 'ምክንያት'],
    ],

    'verification' => [
        'summary' => [
            'ok' => 'ሁሉም :days ቀናት ከማኅተማቸው ጋር ይዛመዳሉ። :entries ምዝገባዎች ተፈትሸዋል።',
            'pending' => ':days ቀናት ታይተው :entries ምዝገባዎች ተፈትሸዋል። አንዳንድ ቀናት ገና አልታተሙም፤ ሌሎቹ ከማኅተማቸው ጋር ይዛመዳሉ።',
            'mismatch' => 'ከ:days ቀናት ቢያንስ አንዱ ከማኅተሙ ጋር አይዛመድም። :entries ምዝገባዎች ተፈትሸዋል።',
        ],
        'not_checked' => 'በዚህ ሪፖርት ያልተመረመሩ፦ ከ:from እስከ :before (ሳይጨምር) ያሉ ቀናት። አንድ ሪፖርት 400 ቀናትን ይሸፍናል፤ ለቀደሙት ቀናት የራሳቸውን ሪፖርት ይጠይቁ።',
        'anchors_waiting' => ':count ማኅተሞች ገና ወደ ውጭው መልሕቅ አልደረሱም።',
        'columns' => ['day' => 'ቀን (UTC)', 'state' => 'ውጤት', 'entries' => 'ምዝገባዎች', 'removed' => 'በማቆያ ደንብ የተወገዱ', 'seal' => 'ማኅተም'],
        'state' => ['ok' => 'ይዛመዳል', 'pending' => 'ገና አልታተመም', 'mismatch' => 'አይዛመድም'],
        'retroactive' => 'ዘግይቶ የታተመ',
        'kind' => [
            'entry_changed' => 'ምዝገባ ተቀይሯል', 'link_missing' => 'ማያያዣ ጠፍቷል', 'link_changed' => 'ማያያዣ ተቀይሯል', 'entry_missing' => 'ምዝገባ ጠፍቷል',
            'entry_without_link' => 'ምዝገባው በሰንሰለቱ ውስጥ የለም', 'seal_changed' => 'ማኅተሙ ተቀይሯል', 'seal_differs' => 'ምዝገባዎቹ ከማኅተሙ ጋር አይገጥሙም',
        ],
    ],

    'integrity' => [
        'title' => 'ትክክለኛነት', 'sub' => 'እያንዳንዱ ቀን በሁሉም ምዝገባዎቹ እና በቀደመው ማኅተም ላይ የተመሰረተ ማኅተም ያገኛል። የቆየ ምዝገባ ከተቀየረ ማኅተሙ ይሰበራል።',
        'days' => 'ቀናት', 'day' => 'ቀን (UTC)', 'state' => 'ማኅተም', 'entries' => 'ምዝገባዎች', 'sealed_at' => 'የታተመበት', 'anchor' => 'የውጭ መልሕቅ', 'anchored' => 'በውጭ ተቀምጧል', 'not_anchored' => 'በመጠባበቅ ላይ', 'no_anchor' => 'አልተዋቀረም',
        'anchor_off' => 'የውጭ መልሕቅ አልተዋቀረም። ማኅተሞቹ የሚቀመጡት በዚህ ሥርዓት ብቻ ነው።', 'anchor_ok' => 'ማኅተሞቹ ከዚህ ሥርዓት ውጭም ይቀመጣሉ። የመጨረሻ ቀን፦ :day።', 'anchor_waiting' => ':count ማኅተሞች የውጭውን መልሕቅ እየጠበቁ ነው።',
        'checks' => 'የመጨረሻ ፍተሻዎች', 'check_when' => 'መቼ', 'check_range' => 'ቀናት', 'check_result' => 'ውጤት', 'check_by' => 'ያስጀመረው', 'no_checks' => 'እስካሁን ፍተሻ የለም። በየሌሊቱ አንድ ይካሄዳል።',
        'trigger' => ['nightly' => 'የሌሊት ፍተሻ', 'command' => 'ሰው', 'export' => 'ወደ ውጭ መላክ', 'erasure' => 'መሰረዝ', 'retention' => 'ራስ-ሰር ስረዛ'],
        'verify' => 'አሁን ፈትሽ', 'verify_from' => 'የመጀመሪያ ቀን', 'verify_to' => 'የመጨረሻ ቀን', 'verify_started' => 'ፍተሻው ተጀምሯል። ውጤቱ በ"የመጨረሻ ፍተሻዎች" ሥር ይታያል።', 'report' => 'የተፈረመውን ሪፖርት አግኝ',
        'result' => ['ok' => 'ይዛመዳል', 'pending' => 'ይዛመዳል፤ አንዳንድ ቀናት ገና አልታተሙም', 'mismatch' => 'አይዛመድም፦ :day፣ ቦታ :position'], 'table_days' => 'ማኅተሞች በቀን', 'table_checks' => 'የመጨረሻ የትክክለኛነት ፍተሻዎች',
    ],

    'history' => [
        'title' => 'ታሪክ', 'empty' => 'እስካሁን የተመዘገበ ለውጥ የለም።', 'elided' => 'እዚህ ያለ ምዝገባ ተጨማሪ ፈቃድ ይፈልጋል።', 'elided_on' => 'የ:day ምዝገባ ተጨማሪ ፈቃድ ይፈልጋል።',
        'by' => 'በ:name', 'same_request' => 'በዚህ ጥያቄ ሌላ ምን ሆነ', 'show_change' => 'ምን እንደተቀየረ አሳይ', 'hide_change' => 'ምን እንደተቀየረ ደብቅ', 'open_log' => 'በኦዲት መዝገቡ ክፈት',
        'last_changed' => 'መጨረሻ የቀየረው :name፣ :time', 'never_changed' => 'ነባሪ፣ ተቀይሮ አያውቅም', 'older' => 'የቆዩ ምዝገባዎችን አሳይ', 'trace_hidden' => 'የዚህ ጥያቄ ሌሎች :count ምዝገባዎች ለእርስዎ አይታዩም።',
    ],
];
