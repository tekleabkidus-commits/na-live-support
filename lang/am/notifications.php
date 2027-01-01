<?php

declare(strict_types=1);

/* Who hears about what, and how (Doc 16 FR-09, B6-S12), and every notice in words: ids become sentences here, and nothing a customer wrote is ever in one. */
return [
    'title' => 'ማሳወቂያዎች',
    'lead_mine' => 'የእኔ፦ :name። ምን፣ በየት በኩል እንደሚደርስዎት እና ማን እንደወሰነው።',
    'lead_roles' => 'ሰው ለራሱ ካልመረጠ በስተቀር የሥራ ድርሻው የሚያገኘው።',
    'tab' => [
        'nav' => 'የማሳወቂያ ገጾች',
        'mine' => 'የእኔ',
        'roles' => 'የሥራ ድርሻ ነባሪዎች',
    ],
    'channel' => [
        'in_app' => 'በመተግበሪያው',
        'email' => 'ኢሜይል',
        'sms' => 'SMS',
    ],
    'table' => [
        'what' => 'ምን ሲሆን',
        'caption' => 'ማሳወቂያዎችዎ፦ ለእያንዳንዱ ዓይነት አንድ ረድፍ፣ ለእያንዳንዱ መንገድ አንድ ዓምድ',
        'why' => 'ለምን?',
        'why_of' => 'ለምን፦ :what',
        'empty' => 'እዚህ ገና የሚመረጥ ነገር የለም',
        'empty_body' => 'የሥርዓቱ ክፍል የሚነግርዎት ነገር ሲኖረው እዚህ ራሱ ይታያል።',
        'hidden' => ':count ተጨማሪ ዓይነቶች እነዚያን ክፍሎች ለሚያስተዳድሩ ብቻ ይደርሳሉ።',
        'loading' => 'ማሳወቂያዎችዎ እየተነበቡ ነው',
    ],
    'key' => [
        'title' => 'መግለጫ',
        'own_on' => 'በርቷል፣ የእርስዎ ምርጫ',
        'own_off' => 'ጠፍቷል፣ የእርስዎ ምርጫ',
        'follows' => 'የሥራ ድርሻዎን ይከተላል',
        'standard' => 'መደበኛውን ይከተላል',
        'locked' => 'ማጥፋት አይቻልም',
        'closed' => 'በዚህ መንገድ ሊደርስዎት አይችልም',
    ],
    'cell' => [
        'own_on' => 'በርቷል',
        'own_off' => 'ጠፍቷል',
        'role_on' => 'የሚና፦ በርቷል',
        'role_off' => 'የሚና፦ ጠፍቷል',
        'platform_on' => 'መደበኛ፦ በርቷል',
        'platform_off' => 'መደበኛ፦ ጠፍቷል',
        'locked' => 'በርቷል፣ ተቆልፏል',
        'locked_closed' => 'ተቆልፏል፣ ግን አልተከፈተም',
        'instead' => 'በርቷል፣ በምትኩ',
        'closed' => 'የለም',
    ],
    'press' => [
        'on' => 'አብራ',
        'off' => 'አጥፋ',
        'label' => ':what፣ :channel፦ :state። ለመቀየር ይጫኑ።',
        'fixed' => ':what፣ :channel፦ :state።',
        'back' => 'የሥራ ድርሻዬን እንደገና ተከተል',
    ],
    'why' => [
        'platform' => 'የመድረኩ መደበኛ',
        'role' => 'የሥራ ድርሻዎ ነባሪ',
        'own' => 'የእርስዎ ምርጫ',
        'result' => 'ምን ይሆናል',
        'on' => 'በርቷል',
        'off' => 'ጠፍቷል',
        'not_set' => 'አልተወሰነም',
        'follows' => 'ነባሪውን ይከተላል',
    ],
    'result' => [
        'own_on' => ':channel፦ ይደርስዎታል፣ የእርስዎ ምርጫ።',
        'own_off' => ':channel፦ ምንም አይደርስም፣ ምርጫዎ ይበልጣል።',
        'default_on' => ':channel፦ ይደርስዎታል።',
        'default_off' => ':channel፦ ምንም አይደርስም።',
        'closed' => ':channel፦ ገና ሊደርስዎት አይችልም።',
        'mandate' => ':channel፦ ይደርስዎታል፣ ማጥፋትም አይቻልም።',
        'mandate_closed' => ':channel፦ እንዲበራ ተቆልፏል፣ ግን ሊደርስዎት አይችልም። ሌላ መንገድ ይጠቀማል።',
        'instead' => ':channel፦ የተቆለፈው መንገድ ስለማይደርስዎት በምትኩ እዚህ ይደርስዎታል።',
    ],
    'lock' => [
        'title' => 'ይህ ለምን አይጠፋም',
        'by' => ':person፣ :time',
        'somebody' => 'አስተዳዳሪ',
        'keeps' => ':channel እንደበራ ይቆያል። ሌሎቹን መንገዶች እርስዎ ይመርጣሉ።',
        'instead' => ':channel ሊደርስዎት ስለማይችል በምትኩ ወደ :other ይሄዳል። መቆለፍ ማለት ማጥፋት አይቻልም ማለት ነው፤ የግድ በ:channel ይሁን ማለት አይደለም።',
    ],
    'mute' => [
        'title' => 'ፈጣን ዝምታ',
        'body' => 'ኢሜይልና SMS ይቆማሉ። ደወሉ ሁሉንም ማሳወቂያ ያስቀምጥልዎታል።',
        'keep' => '{1} አንድ የተቆለፈ ዓይነት አሁንም ይደርሳል።|[2,*] :count የተቆለፉ ዓይነቶች አሁንም ይደርሳሉ።',
        'two_hours' => 'ለ2 ሰዓት ዝም በል',
        'today' => 'ለዛሬ ዝም በል',
        'until' => 'እስከ :time ዝም ብሏል',
        'end' => 'አሁን አብቃ',
    ],
    'zone' => [
        'label' => 'የሰዓት ሰቅዎ',
        'body' => '"ለዛሬ" እዚያ እኩለ ሌሊት ላይ ያበቃል።',
        'company' => 'ከድርጅቱ ጋር አንድ',
    ],
    'phone' => [
        'title' => 'SMS ወደ ስልክዎ',
        'none' => 'SMS ለማግኘት ቁጥርዎን ይስጡና ይስማሙ። ግዴታ አይደለም።',
        'has' => 'SMS ወደ :phone ይሄዳል።',
        'label' => 'የስልክ ቁጥር ከአገር ኮድ ጋር',
        'consent' => 'በዚህ ቁጥር ስለ ሥራዬ SMS እንዲደርሰኝ እስማማለሁ። በማንኛውም ጊዜ መተው እችላለሁ።',
        'save' => 'ቁጥሩን አስቀምጥ',
        'change' => 'ቁጥሩን ቀይር',
        'remove' => 'ቁጥሩን አስወግድ',
        'says' => 'SMSው በመተግበሪያው የሚጠብቅ ነገር እንዳለ ብቻ ይናገራል። ትኬትም ደንበኛም አይጠቅስም።',
    ],
    'sms' => [
        'module' => 'ለቡድኑ SMS መላክ በድርጅትዎ አልበራም። አስተዳዳሪ በSMS ክፍል ማብራት ይችላል።',
        'gateway' => 'ድርጅትዎ ገና የSMS ግንኙነት የለውም፣ ስለዚህ SMS መላክ አይቻልም።',
        'phone' => 'ስልክ ቁጥር እስኪሰጡና እስኪስማሙ SMS ዝግ ነው። ግዴታ አይደለም።',
        'consent' => 'እስኪስማሙ SMS ዝግ ነው።',
    ],
    'save' => [
        'saved' => 'ተቀምጧል',
        'failed' => ':what፣ :channel አልተቀመጠም፤ ወደ ነበረበት ተመልሷል፦ :state',
        'others' => 'ሌላው ሁሉ ተቀምጧል።',
        'again' => 'እንደገና ሞክር',
    ],
    'narrow' => [
        'title' => 'ለመቀየር ሰፊ ማያ ገጽ ያስፈልጋል',
        'body' => 'እዚህ ሁሉንም ማንበብ ይችላሉ። ፈጣን ዝምታ ከየትም ይሠራል።',
    ],
    'refused' => [
        'mandated' => 'ይህን ማጥፋት አይቻልም። ማን እና ለምን እንደወሰነ ገጹ ይናገራል።',
        'closed' => 'SMS ገና ሊደርስዎት አይችልም። መጀመሪያ ቁጥርዎን ይስጡና ይስማሙ።',
        'phone' => 'ይህ የአገር ኮድ ያለው ስልክ ቁጥር አይደለም። ምሳሌ፦ +251 911 234 567',
        'consent' => 'ያለ ስምምነትዎ SMS አይላክም፣ ስለዚህ ቁጥሩ አልተቀመጠም።',
        'reason' => 'ለምን እንደሆነ ይጻፉ። መቆለፊያውን የሚያይ ሁሉ ያነበዋል።',
    ],
    'roles' => [
        'pick' => 'የሥራ ድርሻ',
        'people' => '{0} ማንም የለውም|{1} አንድ ሰው|[2,*] :count ሰዎች',
        'caption' => 'የ:role ነባሪዎች',
        'lead' => 'ይህ መካከለኛው እርከን ነው። ሰዎች ለራሳቸው ካልመረጡ በስተቀር በዚህ የሥራ ድርሻ ያሉ ምን እንደሚያገኙ ይወስናል።',
        'standard' => 'መደበኛ፦ :state',
        'set_on' => 'ለዚህ ሚና በርቷል',
        'set_off' => 'ለዚህ ሚና ጠፍቷል',
        'locked' => 'እንዲበራ ተቆልፏል',
        'choose' => ':what፣ :channel',
        'option_standard' => 'መደበኛ (:state)',
        'option_on' => 'በርቷል',
        'option_off' => 'ጠፍቷል',
        'ask_title' => ':what፣ :channel፦ :state',
        'reaches' => '{0} ይህ የማንንም አይቀይርም።|{1} ይህ አንድ ሰው የሚደርሰውን ይቀይራል።|[2,*] ይህ :count ሰዎች የሚደርሳቸውን ይቀይራል።',
        'chose' => '{1} አንድ ሰው እዚህ ለራሱ መርጧል። ምርጫው ይቆያል፦ ነባሪ የሰውን ምርጫ አይሽርም።|[2,*] :count ሰዎች እዚህ ለራሳቸው መርጠዋል። ምርጫቸው ይቆያል፦ ነባሪ የሰውን ምርጫ አይሽርም።',
        'save' => '{0} አስቀምጥ|{1} ለአንድ ሰው አስቀምጥ|[2,*] ለ:count ሰዎች አስቀምጥ',
        'cancel' => 'ተው',
        'lock' => 'ቆልፍ',
        'unlock' => 'ክፈት',
        'lock_label' => ':what፣ :channel በዚህ ሚና ማንም እንዳያጠፋው ቆልፍ',
        'unlock_label' => ':what፣ :channel ክፈት',
        'lock_title' => 'ከእንግዲህ በ:role ሚና ያለ ማንም ይህን ማጥፋት አይችልም',
        'lock_body' => ':what ሁልጊዜ ይደርሳል፦ :channel። ያ ለአንድ ሰው የማይደርስ ከሆነ ቀጣዩ መንገድ ይጠቀማል። የሚመለከታቸው ሁሉ ስምዎንና ምክንያትዎን ማንበብ ይችላሉ።',
        'lock_reason' => 'ለምን',
        'lock_hint' => 'ባልደረባ የሚረዳው አንድ ዓረፍተ ነገር',
        'lock_yes' => 'እንዲበራ ቆልፍ',
        'unlock_title' => 'ይህን ለ:role ሚና ልክፈት?',
        'unlock_body' => 'በዚህ ሚና ያለ ሁሉ እንደገና ለራሱ ይወስናል።',
        'waits' => 'መጀመሪያ ሁለተኛ ሰው መስማማት አለበት። እስከዚያ ምንም አይቀየርም።',
        'pending_on' => ':channel እንዲበራ ቆልፍ',
        'pending_off' => ':channel ክፈት',
        'read_only' => 'ይህን ገጽ ማንበብ ይችላሉ። ለመቀየር ቅንብሮችን የማስተካከል ፈቃድ ያስፈልጋል።',
        'sms_note' => 'SMS የሚደርሰው ቁጥር ለሰጡና ለተስማሙ ብቻ ነው።',
    ],
    'file_until' => 'ፋይሉ እስከ :day ይቀመጣል።',
    'family' => [
        'assignment' => 'ትኬት ወደ እኔ ሲመጣ',
        'mention' => 'በማስታወሻ ውስጥ ሲጠቅሱኝ',
        'follower' => 'የምከታተለው ትኬት ሲቀየር',
        'escalation' => 'ትኬት ወደ እኔ ከፍ ሲደረግ',
        'sla' => 'የመልስ ጊዜ ሊያልፍ ሲቃረብ',
        'window_closing' => 'የመልስ መስኮት ሲዘጋ',
        'reply_failed' => 'መልሴ ሳይላክ ሲቀር',
        'bulk' => 'የጀመርኩት ትልቅ ሥራ ሲጠናቀቅ',
        'broadcast' => 'ተቆጣጣሪ ለወረፋው ሲጽፍ',
        'automation' => 'ራስ-ሰር ደንብ ሲነግረኝ',
        'knowledge' => 'ጽሑፍ እኔን ሲፈልግ',
        'report' => 'ሪፖርት ሲዘጋጅ',
        'queues' => 'ወረፋ ወይም ትኬት ሲቆም',
        'channel' => 'ቻናል ሲቋረጥ',
        'gateway' => 'የSMS ግንኙነት ችግር ሲኖረው',
        'ai' => 'AI ያልተለመደ ነገር ሲያደርግ',
        'workspace' => 'የድርጅቱ ቅንብሮች ሰው ሲፈልጉ',
        'security' => 'ስለ መለያዬ ደህንነት የሆነ ነገር ሲኖር',
    ],
    'category' => [
        'inbox_reopened' => 'የእኔ ትኬት እንደገና ተከፈተ',
        'inbox_pulled_in' => 'ለጊዜው ወደ ወረፋ ተጨመርኩ',
        'sms_broadcast_finished' => 'የSMS ስርጭቴ ተጠናቀቀ',
        'automation_problem' => 'ራስ-ሰር ደንብ ቆመ',
        'workspace_quota' => 'የዕቅዱ ገደብ ሊያልቅ ነው',
        'workspace_sender' => 'የላኪ አድራሻ ማረጋገጫውን አጣ',
        'workspace_email_plain' => 'አንድ ኢሜይል ገጽታውን አጣ',
        'workspace_approval' => 'ለውጥ ሁለተኛ ሰው ይጠብቃል',
    ],
    'purpose' => [
        'auth' => 'የመግቢያ ኢሜይል',
        'notifications' => 'ማሳወቂያዎች',
        'reports' => 'ሪፖርቶች',
    ],
    'say' => [
        'other' => 'የሚጠብቅዎት ነገር አለ',
        'inbox_assignment' => [
            'title' => ':ticket ለእርስዎ ተመድቧል',
            'text' => 'ውይይቱን ለማንበብ ይክፈቱት።',
        ],
        'inbox_reopened' => [
            'title' => ':ticket እንደገና ተከፍቷል',
            'text' => 'ደንበኛው በእርስዎ ትኬት ላይ እንደገና ጽፈዋል።',
        ],
        'inbox_pulled_in' => [
            'title' => 'ወደ :queue ወረፋ ተጨምረዋል',
            'text' => 'ለጊዜው ከእሱም ትኬቶች ይደርስዎታል።',
        ],
        'inbox_mention' => [
            'title' => 'በ:ticket ማስታወሻ ላይ ተጠቅሰዋል',
            'text' => 'ያንን ማስታወሻ ማንበብ የሚችሉት ባልደረቦች ብቻ ናቸው።',
        ],
        'inbox_follower' => [
            'title' => 'በሚከታተሉት :ticket ላይ አዲስ ነገር አለ',
        ],
        'inbox_follower_status' => [
            'title' => 'የሚከታተሉት :ticket አዲስ ሁኔታ አለው',
        ],
        'inbox_follower_reply' => [
            'title' => 'የሚከታተሉት :ticket መልስ አግኝቷል',
        ],
        'inbox_follower_escalation' => [
            'title' => 'የሚከታተሉት :ticket ከፍ ተደርጓል',
        ],
        'inbox_follower_added' => [
            'title' => 'አሁን :ticketን ይከታተላሉ',
            'text' => 'ባልደረባ ጨምረውዎታል። ስለ ለውጦቹ ይሰማሉ።',
        ],
        'inbox_escalation' => [
            'title' => ':ticket ወደ እርስዎ ከፍ ተደርጓል',
            'text' => 'በላዩ ያለው ማስታወሻ ምክንያቱን ይናገራል።',
        ],
        'inbox_escalation_back' => [
            'title' => ':ticket ወደ እርስዎ ተመልሷል',
            'text' => 'ከእንግዲህ ከፍ የተደረገ አይደለም።',
        ],
        'inbox_escalation_rerouted' => [
            'title' => ':ticket፦ ከፍ ያደረጉለት ሰው የለም',
            'text' => 'አሁን በተቆጣጣሪዎች እጅ ነው።',
        ],
        'inbox_sla_warning' => [
            'title' => 'የ:ticket የመልስ ጊዜ ትኩረት ይፈልጋል',
        ],
        'inbox_sla_warning_soon' => [
            'title' => 'የ:ticket የመልስ ጊዜ ሊያልፍ ነው',
            'text' => 'ለመመለስ አሁንም ጊዜ አለ።',
        ],
        'inbox_sla_warning_missed' => [
            'title' => 'የ:ticket የመልስ ጊዜ አልፏል',
            'text' => 'ደንበኛው ከተገባው ቃል በላይ እየጠበቁ ነው።',
        ],
        'inbox_window_closing' => [
            'title' => 'የ:ticket የመልስ መስኮት እየተዘጋ ነው',
            'text' => 'ከዚያ በኋላ ደንበኛው እስኪጽፉ ቴሌግራም መልእክት አይቀበልም።',
        ],
        'telegram_window_closing' => [
            'title' => 'የ:ticket የመልስ መስኮት እየተዘጋ ነው',
            'text' => 'ከዚያ በኋላ ደንበኛው እስኪጽፉ ቴሌግራም መልእክት አይቀበልም።',
        ],
        'inbox_bulk_completed' => [
            'title' => 'የጅምላ ማስተካከያዎ ተጠናቋል፦ :ok ተሠርቷል፣ :failed አልተሠራም',
        ],
        'inbox_reply_failed' => [
            'title' => 'በ:ticket ላይ የላኩት መልስ አልተላከም',
            'text' => 'ምክንያቱን ለማየትና እንደገና ለመላክ ይክፈቱት።',
        ],
        'sms_broadcast_finished' => [
            'title' => 'የSMS ስርጭትዎ ተጠናቋል፦ :ok ተልኳል፣ :failed አልተሳካም',
        ],
        'sms_broadcast_finished_stopped' => [
            'title' => 'የSMS ስርጭትዎ ቆሟል፦ :ok አስቀድመው ተልከዋል',
        ],
        'sms_gateway_health' => [
            'title' => 'የSMS ግንኙነት :gateway ተቀይሯል',
        ],
        'sms_gateway_health_down' => [
            'title' => 'የSMS ግንኙነት :gateway ተቋርጧል',
            'text' => 'ሌላ ግንኙነት ካለ SMS በእሱ በኩል ይሄዳል።',
        ],
        'sms_gateway_health_degraded' => [
            'title' => 'የSMS ግንኙነት :gateway ችግር አለበት',
            'text' => 'አንዳንድ SMS ዘግይተው ወይም ጨርሶ ላይደርሱ ይችላሉ።',
        ],
        'sms_gateway_health_healthy' => [
            'title' => 'የSMS ግንኙነት :gateway እንደገና ይሠራል',
        ],
        'sms_cost_threshold' => [
            'title' => 'የዚህ ወር የSMS ወጪ ያስቀመጡትን ምልክት አልፏል',
            'text' => ':spend :currency ወጥቷል፣ ምልክትዎ :threshold :currency ነው።',
        ],
        'telegram_connection_state' => [
            'title' => 'የቴሌግራም አካውንት :account ተቀይሯል',
            'text' => 'ምላሾች መላካቸውን ለማየት የቦቶች ገጽን ይክፈቱ።',
        ],
        'telegram_connection_pending' => [
            'title' => 'የቴሌግራም አካውንት :account ማረጋገጫ ይጠብቃል',
            'text' => 'ሰው እስኪቀበለው መልእክቶቹ አይደርሱም።',
        ],
        'telegram_connection_flap_digest' => [
            'title' => 'የቴሌግራም አካውንት :account በተደጋጋሚ እየተቋረጠ ይመለሳል',
        ],
        'telegram_misconfigured_source' => [
            'title' => 'ቦቱ :bot ያልተዘጋጀለት መልእክት እየደረሰው ነው',
            'text' => 'ተቀምጠዋል። የቦቱን አሠራር ይቀይሩ ወይም አካውንቱን ያላቅቁ።',
        ],
        'telegram_webhook_silent' => [
            'title' => 'ቦቱ :bot ዝም ብሏል',
            'text' => 'ቴሌግራም መልእክቶችን ይዟል፣ ግን አይደርሱም። በቦቶች ገጽ ላይ እንደገና ያገናኙት።',
        ],
        'ai_killswitch_changed' => [
            'title' => 'የAI ማቆሚያ ተቀይሯል',
            'text' => 'የማቆሚያዎቹ ገጽ አሁን የሚሠራውን ያሳያል።',
        ],
        'ai_quota_80' => [
            'title' => 'AI የዛሬውን ገደብ :percent% ተጠቅሟል',
            'text' => 'ሲያልቅ AI እስከ ነገ ይቆማል።',
        ],
        'ai_quota_80_full' => [
            'title' => 'የAI የዛሬ ገደብ አልቋል',
            'text' => 'ነገ እንደገና ይጀምራል። ባልደረቦች አሁንም መመለስ ይችላሉ።',
        ],
        'ai_anomaly' => [
            'title' => 'AI ያልተለመደ ነገር አስተውሏል',
            'text' => 'በመልእክት ሳጥኑ ከሚያዩት ጋር ያወዳድሩት።',
        ],
        'ai_digest' => [
            'title' => 'የዕለቱ ማጠቃለያዎ ዝግጁ ነው',
        ],
        'kb_review_requested' => [
            'title' => 'ጽሑፍ ግምገማዎን ይጠብቃል',
        ],
        'kb_changes_requested' => [
            'title' => 'ጽሑፍዎ ማስተካከያ ይፈልጋል',
            'text' => 'ገምጋሚው አስተያየት ትተዋል።',
        ],
        'kb_lock_taken_over' => [
            'title' => 'እያስተካከሉት የነበረውን ጽሑፍ ባልደረባ ተረክበዋል',
            'text' => 'ያስቀመጡት ተጠብቋል።',
        ],
        'routing_broadcast' => [
            'title' => ':person ለ:queue ወረፋ',
            'text' => ':note',
        ],
        'routing_no_skill_match' => [
            'title' => 'በ:queue ያሉ :count ትኬቶች የሚረከባቸው አላገኙም',
            'text' => 'የሚያስፈልገውን ቋንቋ የሚችል ማንም መስመር ላይ የለም።',
        ],
        'routing_rescue_flagged' => [
            'title' => ':ticket ቆሟል',
            'text' => 'የሚያየው ሰው ይፈልጋል።',
        ],
        'routing_rescue_flagged_heartbeat_lost' => [
            'title' => ':ticket ከሄደ ሰው ጋር ነው',
            'text' => 'ደንበኛው እየጠበቁ ነው። ለሌላ ሰው ይስጡት።',
        ],
        'routing_rescue_flagged_channel_unreachable' => [
            'title' => ':ticket፦ ደንበኛውን ማግኘት አይቻልም',
            'text' => 'ቻናሉ አሁን መልእክት አይቀበልም።',
        ],
        'routing_rescue_flagged_returned' => [
            'title' => ':ticket ወደ ወረፋው ተመልሷል',
            'text' => 'የያዘው ሰው ለረጅም ጊዜ አልነበረም።',
        ],
        'routing_pull_in_recurring' => [
            'title' => ':person በዚህ ሳምንት በተደጋጋሚ ወደ :queue ተጨምረዋል',
            'text' => 'ምናልባት አባሉ ቢሆኑ ይሻላል።',
        ],
        'automation_rule' => [
            'title' => 'ደንቡ :rule ስለ :ticket ይነግርዎታል',
        ],
        'automation_problem' => [
            'title' => 'ራስ-ሰር ደንብ ትኩረት ይፈልጋል',
        ],
        'automation_problem_guard' => [
            'title' => 'ደንቡ :rule ራሱን ደጋግሞ ስለጀመረ ቆሟል',
            'text' => 'ምን እንደሚያስጀምረው ይመልከቱ።',
        ],
        'automation_problem_webhook' => [
            'title' => 'ደንቡ :rule የሚጠራው አድራሻ አይመልስም',
            'text' => 'ከስምንት ሙከራ በኋላ ጠፍቷል። አድራሻውን ያረጋግጡና እንደገና ያብሩት።',
        ],
        'workspace_quota' => [
            'title' => ':quota፦ :percent% ተጠቅሟል',
            'text' => 'ገጹ ምን ያህል እንደቀረ ያሳያል።',
        ],
        'workspace_quota_full' => [
            'title' => ':quota፦ አልቋል',
            'text' => 'እንደገና ቦታ እስኪኖር ከዚያ በላይ ያለው አይቀበልም።',
        ],
        'workspace_sender' => [
            'title' => ':domain ማረጋገጫውን ስላጣ ኢሜይል ከመድረኩ አድራሻ ይላካል',
            'text' => 'ሁሉም ኢሜይል አሁንም ይደርሳል። የትኛው መዝገብ እንደጎደለ ገጹ ያሳያል።',
        ],
        'workspace_email_plain' => [
            'title' => '“:email” ያለ ገጽታው ይላካል',
            'text' => 'ጽሑፉ አሁንም ይደርሳል። ገጽታው እስኪስተካከል ወደ ቀድሞ ቅጂ ይመልሱት።',
        ],
        // Doc 15 FR-16/FR-17: a link and never a number (P15-19).
        'reports_export_ready' => [
            'title' => 'ፋይልዎ “:report” ተዘጋጅቷል',
            'text' => 'የሚከፈተው ከገቡ በኋላ ነው። :until',
        ],
        'reports_export_failed' => [
            'title' => 'ፋይልዎ “:report” ሊዘጋጅ አልቻለም',
            'text' => 'ምክንያቱን ለማየት ይክፈቱት።',
        ],
        'reports_delivered' => [
            'title' => 'ሪፖርት ተዘጋጅቷል፦ :report',
            'text' => 'ሊንኩ የሚከፈተው ከገቡ በኋላ ነው። ይህ መልእክት ሆን ተብሎ ቁጥር አልያዘም። :until',
        ],
        'reports_schedule_stopped_paused' => [
            'title' => 'የሪፖርት መርሐግብሩ “:report” ቆሟል',
            'text' => 'አንድ ሰው እስኪያየው ድረስ ምንም አይላክም። ምክንያቱን ለማየት ይክፈቱት።',
        ],
        'reports_schedule_stopped_failed' => [
            'title' => 'በመርሐግብር የታቀደው ሪፖርት “:report” ሊላክ አልቻለም',
            'text' => 'ምክንያቱን ለማየት መርሐግብሩን ይክፈቱ።',
        ],
        'reports_schedule_stopped_missed' => [
            'title' => 'በመርሐግብር የታቀደው ሪፖርት “:report” በሰዓቱ አልተላከም',
            'text' => 'ምክንያቱን ለማየት መርሐግብሩን ይክፈቱ።',
        ],
        'reports_schedule_stopped' => [
            'title' => 'የሪፖርት መርሐግብሩ “:report” ሰው ይፈልጋል',
            'text' => 'ምክንያቱን ለማየት ይክፈቱት።',
        ],
        'workspace_approval' => [
            'title' => 'ለውጥ ሁለተኛ ሰው ይጠብቃል',
            'text' => ':person ጠይቀዋል። መስማማት ወይም እምቢ ማለት ይችላሉ።',
        ],
        'customers_merge_completed' => [
            'title' => 'ሁለት ደንበኞች አሁን አንድ ሆነዋል',
        ],
        'customers_export_ready' => [
            'title' => 'የደንበኛ ፋይልዎ ዝግጁ ነው',
        ],
        'security_staff_sms' => [
            'title' => 'በመለያዎ ላይ የተቀየረ ነገር አለ',
            'text' => 'እርስዎ ካልሆኑ አሁኑኑ የይለፍ ቃልዎን ይቀይሩ።',
        ],
    ],
];
