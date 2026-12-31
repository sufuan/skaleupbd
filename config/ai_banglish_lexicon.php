<?php

/**
 * Maintained Banglish (Romanized Bengali) lexicon for deterministic language
 * detection (Phase 4 Part A3).
 *
 * Kept in config so operators can add regional spellings without changing logic.
 */
return [
    // Distinctively Banglish tokens (never ambiguous with standard English words).
    'words' => [
        // Price & bargaining (note: "taka" and "tk" alone are excluded because they are standard BDT currency words in English too)
        'dam', 'daam', 'damta', 'damkoto', 'koto', 'kto', 'kt', 'takay',
        'kom', 'koman', 'komano', 'kombe', 'komay', 'komiye', 'ektu', 'rakhen', 'rakhben',
        'mulyo', 'sesh', 'shesh', 'lastdam',

        // Availability & questioning
        'ache', 'ase', 'achen', 'asen', 'achi', 'asi', 'nai', 'nei', 'thakbe', 'pabo',
        'pawa', 'paowa', 'jabe', 'ki', 'keno', 'kivabe', 'kibhabe', 'kobe', 'kokhon',
        'kothay', 'kothai', 'kemon', 'kmn', 'kon', 'konta', 'koyta', 'koydin',

        // Pronouns, particles & politeness
        'vai', 'vaiya', 'bhai', 'bhaiya', 'apu', 'apa', 'dada', 'didi', 'bro',
        'ami', 'amar', 'amader', 'tumi', 'tomar', 'apni', 'apnar', 'apnader',
        'eta', 'eita', 'oita', 'seta', 'sheta', 'ei', 'oi', 'ta', 'ti', 'gulo', 'gula',
        'ager', 'agerta', 'pore', 'ekhon', 'akhon', 'ekta', 'ekti', 'duita', 'tinta',
        'ar', 'r', 'na', 'ha', 'hae', 'han', 'ji', 'jee', 'accha', 'acha', 'thik', 'thk',
        'bolo', 'bolen', 'bolun', 'janan', 'janaben', 'dao', 'den', 'din', 'deben', 'diben',
        'dibo', 'debo', 'nibo', 'nebo', 'nite', 'niben', 'chai', 'lagbe', 'lagbena',
        'hobe', 'hobena', 'hoy', 'hoyni', 'hoye', 'hoyeche', 'korbo', 'korte', 'koren',
        'korun', 'korlam', 'korechi', 'kora', 'kore', 'pathan', 'pathaben', 'pathiyechi',
        'pathalam', 'pelam', 'peyechi', 'paini', 'dekhai', 'dekhao', 'dekhan', 'dekhbo',
        'dekhe', 'dekhlam', 'dekhchilam', 'bhalo', 'valo', 'baje', 'sundor', 'shundor',
        'dhonnobad', 'dhonnyobad', 'salam', 'assalamu', 'alaikum', 'walaikum', 'adab',

        // F-commerce Banglish words (excludes product/brand loanwords used in pure English like panjabi, saree, bkash)
        'kapor', 'rong', 'saiz',
        'sada', 'kalo', 'lal', 'nil', 'sobuj', 'holud', 'golapi', 'badami',
        'thikana', 'nam', 'elaka', 'elakay', 'bahire', 'baire', 'vitore', 'bhitore',
        'dhakar', 'shara', 'deshe', 'grame', 'upojela', 'jela', 'thana',
        'ferot', 'batil', 'bodle', 'bodlate', 'vul', 'bhul', 'noshto', 'vanga', 'chera',
        'paikari', 'manush', 'keu', 'kotha', 'bolte', 'parbo', 'parben', 'parina',
        'bujhi', 'bujhini', 'janina', 'lagche', 'hocche', 'cholche', 'dorkar', 'jaruri',
        'ajke', 'ajkei', 'kal', 'kalke', 'kalker', 'poroshu', 'tara', 'taratari', 'druto',
        'bikash', 'ogrim', 'hate', 'peye', 'khule', 'rekhe', 'dokan',
        'dokaner', 'dokane', 'onno', 'ora', 'chilo', 'barayechen', 'pochondo', 'vebe',
    ],

    // Customer opt-out phrases (Part B1) kept alongside lexicon for clean maintenance.
    'opt_out_phrases' => [
        'stop', 'unsubscribe', 'stop messaging', 'dont message me', "don't message me",
        'বন্ধ করো', 'বন্ধ করুন', 'আর মেসেজ দিবেন না', 'আর মেসেজ দিও না', 'মেসেজ বন্ধ করুন',
        'ar message diben na', 'message bondho koren', 'message bondho korun',
    ],

    // Consolidated spam, abuse (RuralAiReplyBrain + RuleBrainService), and wholesale lexicons
    // so PolicyEngine has ZERO dependency on legacy RuleBrainService::INTENTS.
    'spam_keywords' => [
        'follower', 'ফলোয়ার', 'সস্তায় follower', 'cheap follower', 'like কিনুন',
        'free money', 'click here', 'click link', 'earn money', 'make money',
        'casino', 'ক্যাসিনো', 'betting', 'বাজি', 'ফ্রি টাকা', 'টাকা ইনকাম',
        'লিংকে ক্লিক', 'crypto', 'double investment', 'lottery', 'লটারি',
    ],

    'abuse_keywords' => [
        'গুয়া', 'গুয়া', 'গুয়ার', 'গুয়ার', 'শালা', 'শালার', 'হালার', 'হালা',
        'বালের', 'বাল ', 'মাদারচোদ', 'চোদা', 'চুদ', 'বাইনচোদ', 'খানকি', 'মাগি', 'মাগির পোলা',
        'কুত্তার', 'কুত্তার বাচ্চা', 'হারামজাদা', 'হারামি', 'শুয়োরের', 'শুয়োরের', 'লাথি', 'ব্লক মাইরা',
        'fuck', 'bitch', 'bastard', 'motherfucker', 'madarchod', 'haramjada', 'shala', 'asshole',
    ],

    'wholesale_keywords' => [
        'পাইকারি', 'পাইকারী', 'হোলসেল', 'রিসেল', 'রিসেলার', 'ডিলার', 'ডিস্ট্রিবিউটর',
        'বাল্ক', 'অনেক পিস', 'কার্টন', 'ডজন', 'বেশি পরিমাণে',
        'paikari', 'wholesale', 'whole sale', 'reseller', 'resell', 'dealer', 'distributor', 'bulk', 'bulk order', 'dozen', 'carton',
    ],
];
