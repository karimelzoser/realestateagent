<?php
declare(strict_types=1);
/**
 * UI strings: English and Arabic. Arabic switches the whole admin to RTL.
 * t('key') returns the string in the current UI language; missing keys fall back to English, then to the key itself.
 */
function ui_lang(): string {
    $l = (string)($_SESSION['lang'] ?? '');
    if ($l === '' && !empty($_SESSION['admin'])) {
        $a = row('SELECT locale FROM admins WHERE id=?', [(int)$_SESSION['admin']]);
        $l = (string)($a['locale'] ?? 'en');
    }
    if ($l === '') $l = (string)cfg('ui_lang', 'en');
    return in_array($l, ['ar', 'en'], true) ? $l : 'en';
}
function ui_dir(): string { return ui_lang() === 'ar' ? 'rtl' : 'ltr'; }
function is_rtl(): bool { return ui_lang() === 'ar'; }

function t(string $key, array $args = []): string {
    $d = i18n_dict();
    $s = $d[$key][ui_lang()] ?? $d[$key]['en'] ?? str_replace('_', ' ', $key);
    foreach ($args as $k => $v) $s = str_replace('{' . $k . '}', (string)$v, $s);
    return $s;
}
/** Pick the Arabic or English name of a bilingual DB row (stages, doc types...). */
function pick(array $row, string $enCol, string $arCol): string {
    return ui_lang() === 'ar' ? (string)($row[$arCol] ?? $row[$enCol] ?? '') : (string)($row[$enCol] ?? '');
}
/** "3 minutes ago" style, in the current language. */
function ago(?string $ts): string {
    if (!$ts) return '';
    $d = time() - strtotime($ts);
    if ($d < 45) return t('just_now');
    if ($d < 3600) { $m = (int)floor($d / 60); return ui_lang() === 'ar' ? "من {$m} د" : "{$m}m ago"; }
    if ($d < 86400) { $hh = (int)floor($d / 3600); return ui_lang() === 'ar' ? "من {$hh} س" : "{$hh}h ago"; }
    if ($d < 7 * 86400) { $dd = (int)floor($d / 86400); return ui_lang() === 'ar' ? "من {$dd} يوم" : "{$dd}d ago"; }
    return date('j M', strtotime($ts));
}
function money_egp($v): string {
    if ($v === null || $v === '') return '—';
    $v = (float)$v;
    if ($v >= 1000000) return rtrim(rtrim(number_format($v / 1000000, 2, '.', ','), '0'), '.') . 'M';
    if ($v >= 1000) return rtrim(rtrim(number_format($v / 1000, 1, '.', ','), '0'), '.') . 'K';
    return number_format($v);
}
function i18n_dict(): array {
    static $d = null;
    if ($d !== null) return $d;
    return $d = [
        // shell
        'app_name' => ['en' => 'ASK CRM', 'ar' => 'ASK CRM'],
        'app_tagline' => ['en' => 'Real estate conversations', 'ar' => 'محادثات العقارات'],
        'dashboard' => ['en' => 'Dashboard', 'ar' => 'لوحة التحكم'],
        'inbox' => ['en' => 'Inbox', 'ar' => 'المحادثات'],
        'pipeline' => ['en' => 'Pipeline', 'ar' => 'خط البيع'],
        'leads' => ['en' => 'Leads', 'ar' => 'العملاء'],
        'catalog' => ['en' => 'Catalog', 'ar' => 'الكتالوج'],
        'knowledge' => ['en' => 'Knowledge', 'ar' => 'المعرفة'],
        'templates' => ['en' => 'Templates', 'ar' => 'القوالب'],
        'settings' => ['en' => 'Settings', 'ar' => 'الإعدادات'],
        'diagnostics' => ['en' => 'Diagnostics', 'ar' => 'الفحص'],
        'tasks' => ['en' => 'Tasks', 'ar' => 'المهام'],
        'team' => ['en' => 'Team', 'ar' => 'الفريق'],
        'ai_control' => ['en' => 'AI control', 'ar' => 'تحكم الذكاء'],
        'brokerages' => ['en' => 'Brokerages', 'ar' => 'الشركات'],
        'viewings' => ['en' => 'Viewings', 'ar' => 'المعاينات'],
        'switch_brokerage' => ['en' => 'Brokerage', 'ar' => 'الشركة'],
        'language' => ['en' => 'Language', 'ar' => 'اللغة'],
        'dark_mode' => ['en' => 'Dark mode', 'ar' => 'الوضع الليلي'],
        'logout' => ['en' => 'Log out', 'ar' => 'خروج'],
        'profile' => ['en' => 'Profile', 'ar' => 'الملف'],
        'search' => ['en' => 'Search', 'ar' => 'بحث'],
        'close' => ['en' => 'Close', 'ar' => 'إغلاق'],
        'cancel' => ['en' => 'Cancel', 'ar' => 'إلغاء'],
        'save' => ['en' => 'Save', 'ar' => 'حفظ'],
        'save_changes' => ['en' => 'Save changes', 'ar' => 'حفظ التغييرات'],
        'delete' => ['en' => 'Delete', 'ar' => 'حذف'],
        'edit' => ['en' => 'Edit', 'ar' => 'تعديل'],
        'add' => ['en' => 'Add', 'ar' => 'إضافة'],
        'add_brokerage' => ['en' => 'Add another brokerage', 'ar' => 'إضافة شركة عقارية أخرى'],
        'brokerage_name' => ['en' => 'Brokerage name', 'ar' => 'اسم الشركة العقارية'],
        'assistant_name' => ['en' => 'Assistant name', 'ar' => 'اسم المساعدة'],
        'create' => ['en' => 'Create', 'ar' => 'إنشاء'],
        'back' => ['en' => 'Back', 'ar' => 'رجوع'],
        'open' => ['en' => 'Open', 'ar' => 'فتح'],
        'send' => ['en' => 'Send', 'ar' => 'إرسال'],
        'sending' => ['en' => 'Sending…', 'ar' => 'جارٍ الإرسال…'],
        'retry' => ['en' => 'Retry', 'ar' => 'إعادة'],
        'none' => ['en' => 'None', 'ar' => 'لا شيء'],
        'optional' => ['en' => 'optional', 'ar' => 'اختياري'],
        'required' => ['en' => 'required', 'ar' => 'مطلوب'],
        'yes' => ['en' => 'Yes', 'ar' => 'نعم'],
        'no' => ['en' => 'No', 'ar' => 'لا'],
        'all' => ['en' => 'All', 'ar' => 'الكل'],
        'today' => ['en' => 'Today', 'ar' => 'اليوم'],
        'yesterday' => ['en' => 'Yesterday', 'ar' => 'أمس'],
        'just_now' => ['en' => 'just now', 'ar' => 'الآن'],
        'you' => ['en' => 'You', 'ar' => 'أنت'],
        'today_at' => ['en' => 'Today', 'ar' => 'اليوم'],
        'showing' => ['en' => 'Showing', 'ar' => 'يظهر'],
        'never' => ['en' => 'never', 'ar' => 'أبداً'],
        'total' => ['en' => 'Total', 'ar' => 'الإجمالي'],
        'actions' => ['en' => 'Actions', 'ar' => 'إجراءات'],
        'loading' => ['en' => 'Loading…', 'ar' => 'جارٍ التحميل…'],
        'copied' => ['en' => 'Copied', 'ar' => 'تم النسخ'],
        'copy' => ['en' => 'Copy', 'ar' => 'نسخ'],
        // auth / install
        'login' => ['en' => 'Log in', 'ar' => 'دخول'],
        'username' => ['en' => 'Username', 'ar' => 'اسم المستخدم'],
        'password' => ['en' => 'Password', 'ar' => 'كلمة المرور'],
        'sign_in' => ['en' => 'Sign in', 'ar' => 'تسجيل الدخول'],
        'wrong_login' => ['en' => 'Wrong username or password.', 'ar' => 'اسم المستخدم أو كلمة المرور غير صحيحة.'],
        'too_many' => ['en' => 'Too many failed attempts. Try again in 10 minutes.', 'ar' => 'محاولات كثيرة خاطئة. جرّب بعد 10 دقائق.'],
        'setup' => ['en' => 'Setup', 'ar' => 'التثبيت'],
        'setup_key' => ['en' => 'Setup key', 'ar' => 'مفتاح التثبيت'],
        'install_now' => ['en' => 'Install now', 'ar' => 'تثبيت الآن'],
        'installed' => ['en' => 'Installed', 'ar' => 'تم التثبيت'],
        // dashboard
        'kpi_new_leads_today' => ['en' => 'New leads today', 'ar' => 'عملاء جدد اليوم'],
        'inbound_week' => ['en' => 'inbound this week', 'ar' => 'واردة هذا الأسبوع'],
        'kpi_open_chats' => ['en' => 'Open conversations', 'ar' => 'محادثات مفتوحة'],
        'kpi_new_leads' => ['en' => 'New leads today', 'ar' => 'عملاء جدد اليوم'],
        'kpi_ai_replies' => ['en' => 'AI replies today', 'ar' => 'ردود الذكاء الاصطناعي اليوم'],
        'kpi_handoffs' => ['en' => 'Waiting for a human', 'ar' => 'بانتظار موظف'],
        'kpi_viewings' => ['en' => 'Viewings this week', 'ar' => 'معاينات هذا الأسبوع'],
        'kpi_response' => ['en' => 'Median first reply', 'ar' => 'متوسط أول رد'],
        'volume' => ['en' => 'Messages per day', 'ar' => 'الرسائل يومياً'],
        'channels' => ['en' => 'Channels', 'ar' => 'القنوات'],
        'needs_attention' => ['en' => 'Needs attention', 'ar' => 'يحتاج انتباه'],
        'recent_activity' => ['en' => 'Recent activity', 'ar' => 'آخر الأنشطة'],
        'pipeline_value' => ['en' => 'Pipeline value', 'ar' => 'قيمة الخط'],
        'by_stage' => ['en' => 'By stage', 'ar' => 'حسب المرحلة'],
        'top_projects' => ['en' => 'Most requested projects', 'ar' => 'أكثر المشاريع طلباً'],
        'no_activity' => ['en' => 'No activity yet. Conversations will show up here.', 'ar' => 'لا يوجد نشاط بعد. ستظهر المحادثات هنا.'],
        'unanswered' => ['en' => 'Unanswered for over 30 minutes', 'ar' => 'بدون رد أكثر من ٣٠ دقيقة'],
        // inbox
        'search_chats' => ['en' => 'Search name or number', 'ar' => 'ابحث بالاسم أو الرقم'],
        'filter_all' => ['en' => 'All', 'ar' => 'الكل'],
        'filter_mine' => ['en' => 'Mine', 'ar' => 'الخاصة بي'],
        'filter_unread' => ['en' => 'Unread', 'ar' => 'غير مقروء'],
        'filter_human' => ['en' => 'Human', 'ar' => 'موظف'],
        'filter_ai' => ['en' => 'AI', 'ar' => 'ذكاء اصطناعي'],
        'ai_on' => ['en' => 'AI is replying', 'ar' => 'الذكاء الاصطناعي يرد'],
        'ai_off' => ['en' => 'You are replying', 'ar' => 'أنت ترد'],
        'mode_paused' => ['en' => 'Paused', 'ar' => 'متوقف'],
        'take_over' => ['en' => 'Take over', 'ar' => 'تولَّ المحادثة'],
        'give_to_ai' => ['en' => 'Give to AI', 'ar' => 'أعطها للذكاء الاصطناعي'],
        'pause_ai' => ['en' => 'Pause', 'ar' => 'إيقاف مؤقت'],
        'write_message' => ['en' => 'Write a message…', 'ar' => 'اكتب رسالة…'],
        'send_reply' => ['en' => 'Send reply', 'ar' => 'إرسال الرد'],
        'quick_replies' => ['en' => 'Quick replies', 'ar' => 'ردود سريعة'],
        'use_template' => ['en' => 'Template', 'ar' => 'قالب'],
        'window_open' => ['en' => 'Free-text window open', 'ar' => 'نافذة الرسائل مفتوحة'],
        'window_closed' => ['en' => '24h window closed: send an approved template to reopen', 'ar' => 'انتهت نافذة ٢٤ ساعة: أرسل قالباً معتمداً لإعادة فتحها'],
        'no_chats' => ['en' => 'No conversations yet', 'ar' => 'لا توجد محادثات بعد'],
        'no_chats_hint' => ['en' => 'When a lead messages your WhatsApp, Instagram or Messenger, the chat appears here.', 'ar' => 'عندما يراسلك عميل على واتساب أو إنستجرام أو ماسنجر، تظهر المحادثة هنا.'],
        'pick_chat' => ['en' => 'Pick a conversation', 'ar' => 'اختر محادثة'],
        'pick_chat_hint' => ['en' => 'The full history, qualification and AI controls appear here.', 'ar' => 'يظهر هنا السجل الكامل والبيانات وأدوات الذكاء الاصطناعي.'],
        'lead_details' => ['en' => 'Lead details', 'ar' => 'بيانات العميل'],
        'qualification' => ['en' => 'Qualification', 'ar' => 'التأهيل'],
        'budget' => ['en' => 'Budget', 'ar' => 'الميزانية'],
        'area' => ['en' => 'Area', 'ar' => 'المنطقة'],
        'unit_type' => ['en' => 'Unit type', 'ar' => 'نوع الوحدة'],
        'purpose' => ['en' => 'Purpose', 'ar' => 'الغرض'],
        'payment' => ['en' => 'Payment', 'ar' => 'الدفع'],
        'down_payment' => ['en' => 'Down payment', 'ar' => 'المقدم'],
        'timeline' => ['en' => 'Timeline', 'ar' => 'التوقيت'],
        'facts' => ['en' => 'What the AI learned', 'ar' => 'ما تعلمه الذكاء الاصطناعي'],
        'memory_summary' => ['en' => 'Conversation summary', 'ar' => 'ملخص المحادثة'],
        'assign' => ['en' => 'Assign', 'ar' => 'إسناد'],
        'unassigned' => ['en' => 'Unassigned', 'ar' => 'غير مسند'],
        'book_viewing' => ['en' => 'Book viewing', 'ar' => 'حجز معاينة'],
        'handoff_reason' => ['en' => 'Handoff reason', 'ar' => 'سبب التحويل'],
        'internal_note' => ['en' => 'Internal note (not sent)', 'ar' => 'ملاحظة داخلية (لا تُرسل)'],
        'add_note' => ['en' => 'Add note', 'ar' => 'إضافة ملاحظة'],
        'transcript' => ['en' => 'Transcript', 'ar' => 'النص'],
        'voice_note' => ['en' => 'Voice note', 'ar' => 'رسالة صوتية'],
        'image' => ['en' => 'Image', 'ar' => 'صورة'],
        'document' => ['en' => 'Document', 'ar' => 'مستند'],
        'delivered' => ['en' => 'Delivered', 'ar' => 'تم التسليم'],
        'read' => ['en' => 'Read', 'ar' => 'تمت القراءة'],
        'failed' => ['en' => 'Failed', 'ar' => 'فشل'],
        'queued' => ['en' => 'Queued', 'ar' => 'في الانتظار'],
        'sent' => ['en' => 'Sent', 'ar' => 'أُرسلت'],
        'typing' => ['en' => 'typing…', 'ar' => 'يكتب…'],
        // pipeline
        'drag_hint' => ['en' => 'Drag a card to move a lead', 'ar' => 'اسحب البطاقة لنقل العميل'],
        'no_leads_stage' => ['en' => 'No leads here', 'ar' => 'لا عملاء هنا'],
        'stage_moved' => ['en' => 'Lead moved', 'ar' => 'تم نقل العميل'],
        'new_lead' => ['en' => 'New lead', 'ar' => 'عميل جديد'],
        'score' => ['en' => 'Score', 'ar' => 'التقييم'],
        'next_action' => ['en' => 'Next action', 'ar' => 'الخطوة التالية'],
        'source' => ['en' => 'Source', 'ar' => 'المصدر'],
        // lead page
        'contact' => ['en' => 'Contact', 'ar' => 'التواصل'],
        'history' => ['en' => 'Conversation', 'ar' => 'المحادثة'],
        'notes' => ['en' => 'Notes', 'ar' => 'ملاحظات'],
        'open_in_inbox' => ['en' => 'Open in inbox', 'ar' => 'افتح في المحادثات'],
        'lead_saved' => ['en' => 'Lead saved', 'ar' => 'تم حفظ العميل'],
        // catalog
        'developers' => ['en' => 'Developers', 'ar' => 'المطورون'],
        'projects' => ['en' => 'Projects', 'ar' => 'المشاريع'],
        'units' => ['en' => 'Units', 'ar' => 'الوحدات'],
        'plans' => ['en' => 'Payment plans', 'ar' => 'خطط السداد'],
        'import_csv' => ['en' => 'Import CSV', 'ar' => 'استيراد CSV'],
        'price' => ['en' => 'Price', 'ar' => 'السعر'],
        'price_as_of' => ['en' => 'Price as of', 'ar' => 'السعر بتاريخ'],
        'status' => ['en' => 'Status', 'ar' => 'الحالة'],
        'available' => ['en' => 'Available', 'ar' => 'متاح'],
        'reserved' => ['en' => 'Reserved', 'ar' => 'محجوز'],
        'sold' => ['en' => 'Sold', 'ar' => 'مباع'],
        'stale' => ['en' => 'Stale', 'ar' => 'قديم'],
        'bedrooms' => ['en' => 'Bedrooms', 'ar' => 'غرف'],
        'size' => ['en' => 'Size', 'ar' => 'المساحة'],
        'project' => ['en' => 'Project', 'ar' => 'المشروع'],
        'developer' => ['en' => 'Developer', 'ar' => 'المطور'],
        'code' => ['en' => 'Code', 'ar' => 'الكود'],
        'add_unit' => ['en' => 'Add unit', 'ar' => 'إضافة وحدة'],
        'no_units' => ['en' => 'No units yet', 'ar' => 'لا وحدات بعد'],
        'no_units_hint' => ['en' => 'Import your inventory CSV so the AI can quote real prices.', 'ar' => 'استورد ملف الوحدات حتى يستطيع الذكاء الاصطناعي ذكر أسعار حقيقية.'],
        // knowledge
        'upload_docs' => ['en' => 'Upload documents', 'ar' => 'ارفع مستندات'],
        'kb_hint' => ['en' => 'Brochures, FAQs, policies, locations: txt, md, csv, html, docx, text PDF.', 'ar' => 'بروشورات وأسئلة شائعة وسياسات ومواقع: txt أو md أو csv أو html أو docx أو PDF نصي.'],
        'retrieval_test' => ['en' => 'Retrieval test', 'ar' => 'اختبار الاسترجاع'],
        'ask_question' => ['en' => 'Ask as a client would', 'ar' => 'اسأل كما يسأل العميل'],
        'chunks' => ['en' => 'chunks', 'ar' => 'مقطع'],
        'reindex' => ['en' => 'Reindex everything', 'ar' => 'إعادة الفهرسة'],
        'no_docs' => ['en' => 'No documents yet', 'ar' => 'لا مستندات بعد'],
        'no_docs_hint' => ['en' => 'Upload a brochure and the AI will answer from it, with a source.', 'ar' => 'ارفع بروشور وسيجيب الذكاء الاصطناعي منه مع ذكر المصدر.'],
        // templates
        'template_name' => ['en' => 'Template name', 'ar' => 'اسم القالب'],
        'template_body' => ['en' => 'Message body', 'ar' => 'نص الرسالة'],
        'category' => ['en' => 'Category', 'ar' => 'الفئة'],
        'use_for' => ['en' => 'Use for', 'ar' => 'يُستخدم في'],
        'followup' => ['en' => 'Follow-up', 'ar' => 'متابعة'],
        'reopen' => ['en' => 'Reopen chat', 'ar' => 'إعادة فتح'],
        'approved' => ['en' => 'Approved', 'ar' => 'معتمد'],
        'pending' => ['en' => 'Pending', 'ar' => 'قيد المراجعة'],
        'no_templates' => ['en' => 'No templates yet', 'ar' => 'لا قوالب بعد'],
        'no_templates_hint' => ['en' => 'WhatsApp only allows free text for 24h after the lead writes. After that, an approved template reopens the chat.', 'ar' => 'واتساب يسمح بالنص الحر ٢٤ ساعة بعد رسالة العميل. بعدها يلزم قالب معتمد لإعادة فتح المحادثة.'],
        'vars_hint' => ['en' => 'Use {{1}}, {{2}} for variables', 'ar' => 'استخدم {{1}} و{{2}} للمتغيرات'],
        // settings
        'general' => ['en' => 'General', 'ar' => 'عام'],
        'persona' => ['en' => 'AI persona', 'ar' => 'شخصية الذكاء الاصطناعي'],
        'channels_tab' => ['en' => 'Channels', 'ar' => 'القنوات'],
        'ai_tab' => ['en' => 'AI & models', 'ar' => 'الذكاء الاصطناعي'],
        'api_tab' => ['en' => 'API', 'ar' => 'واجهة API'],
        'agent_name' => ['en' => 'Assistant name', 'ar' => 'اسم المساعد'],
        'tone' => ['en' => 'Tone', 'ar' => 'النبرة'],
        'tone_warm' => ['en' => 'Warm and friendly', 'ar' => 'ودود وقريب'],
        'tone_professional' => ['en' => 'Professional', 'ar' => 'مهني'],
        'tone_concise' => ['en' => 'Short and direct', 'ar' => 'مختصر ومباشر'],
        'dialect' => ['en' => 'Dialect', 'ar' => 'اللهجة'],
        'dialect_egyptian' => ['en' => 'Egyptian Arabic', 'ar' => 'مصري'],
        'dialect_gulf' => ['en' => 'Gulf Arabic', 'ar' => 'خليجي'],
        'dialect_msa' => ['en' => 'Modern Standard', 'ar' => 'فصحى'],
        'reply_speed' => ['en' => 'Reply pacing', 'ar' => 'إيقاع الرد'],
        'speed_human' => ['en' => 'Human pacing (typing pauses)', 'ar' => 'إيقاع بشري (فترات كتابة)'],
        'speed_instant' => ['en' => 'Instant', 'ar' => 'فوري'],
        'max_bubbles' => ['en' => 'Max bubbles per reply', 'ar' => 'أقصى عدد فقاعات للرد'],
        'emoji_level' => ['en' => 'Emoji use', 'ar' => 'استخدام الإيموجي'],
        'emoji_0' => ['en' => 'Never', 'ar' => 'أبداً'],
        'emoji_1' => ['en' => 'Sometimes', 'ar' => 'أحياناً'],
        'emoji_2' => ['en' => 'Often', 'ar' => 'كثيراً'],
        'voice_reply' => ['en' => 'Reply with a voice note when the lead sends one', 'ar' => 'الرد برسالة صوتية عندما يرسل العميل رسالة صوتية'],
        'voice_name' => ['en' => 'Voice', 'ar' => 'الصوت'],
        'ack_reaction' => ['en' => 'React to acknowledge before replying', 'ar' => 'تفاعل سريع قبل الرد'],
        'followups' => ['en' => 'Follow-ups', 'ar' => 'المتابعات'],
        'followup_enabled' => ['en' => 'Send follow-ups when a lead goes quiet', 'ar' => 'أرسل متابعة عندما يصمت العميل'],
        'followup_hours' => ['en' => 'Follow-up after (hours, comma separated)', 'ar' => 'المتابعة بعد (ساعات، مفصولة بفاصلة)'],
        'quiet_hours' => ['en' => 'Quiet hours', 'ar' => 'ساعات الهدوء'],
        'handoff_value' => ['en' => 'Hand off when budget is above (EGP)', 'ar' => 'حوّل لموظف إذا زادت الميزانية عن (جنيه)'],
        'consultant_phone' => ['en' => 'Consultant WhatsApp for alerts', 'ar' => 'واتساب المستشار للتنبيهات'],
        'extra_instructions' => ['en' => 'Extra instructions for the AI', 'ar' => 'تعليمات إضافية للذكاء الاصطناعي'],
        'brand_color' => ['en' => 'Brand color', 'ar' => 'لون العلامة'],
        'add_channel' => ['en' => 'Connect a channel', 'ar' => 'اربط قناة'],
        'channel_whatsapp' => ['en' => 'WhatsApp Cloud API', 'ar' => 'واتساب كلاود'],
        'channel_instagram' => ['en' => 'Instagram', 'ar' => 'إنستجرام'],
        'channel_messenger' => ['en' => 'Messenger', 'ar' => 'ماسنجر'],
        'token' => ['en' => 'Access token', 'ar' => 'توكن الوصول'],
        'app_secret' => ['en' => 'App secret', 'ar' => 'App secret'],
        'verify_token' => ['en' => 'Verify token', 'ar' => 'توكن التحقق'],
        'callback_url' => ['en' => 'Webhook URL', 'ar' => 'رابط الويب هوك'],
        'test_connection' => ['en' => 'Test connection', 'ar' => 'اختبار الاتصال'],
        'api_token' => ['en' => 'API token', 'ar' => 'توكن API'],
        'generate_token' => ['en' => 'Generate token', 'ar' => 'توليد توكن'],
        'token_once' => ['en' => 'Copy it now: it is shown only once.', 'ar' => 'انسخه الآن: يظهر مرة واحدة فقط.'],
        'openai_key' => ['en' => 'OpenAI key', 'ar' => 'مفتاح OpenAI'],
        'chat_model' => ['en' => 'Chat model', 'ar' => 'موديل المحادثة'],
        'embedding_model' => ['en' => 'Embedding model', 'ar' => 'موديل التضمين'],
        'test_openai' => ['en' => 'Test OpenAI', 'ar' => 'اختبار OpenAI'],
        'secrets_note' => ['en' => 'Secrets are encrypted with your app_key and never shown again.', 'ar' => 'الأسرار مشفرة بمفتاح app_key ولا تظهر مرة أخرى.'],
        'leave_blank' => ['en' => 'leave blank to keep the saved value', 'ar' => 'اتركه فارغاً للاحتفاظ بالقيمة المحفوظة'],
        'danger_zone' => ['en' => 'Danger zone', 'ar' => 'منطقة الخطر'],
        // diagnostics
        'checks' => ['en' => 'Server checks', 'ar' => 'فحص السيرفر'],
        'all_ok' => ['en' => 'Everything checks out', 'ar' => 'كل شيء سليم'],
        'problems' => ['en' => 'Problems found', 'ar' => 'توجد مشاكل'],
        'version' => ['en' => 'Version', 'ar' => 'الإصدار'],
        'run_checks' => ['en' => 'Run checks', 'ar' => 'تشغيل الفحص'],
        // states
        'empty' => ['en' => 'Nothing here yet', 'ar' => 'لا شيء هنا بعد'],
        'error_generic' => ['en' => 'Something went wrong. The details are in Diagnostics.', 'ar' => 'حدث خطأ. التفاصيل في صفحة الفحص.'],
        'not_allowed' => ['en' => 'You do not have access to this.', 'ar' => 'لا تملك صلاحية لهذا.'],
        'select_brokerage_first' => ['en' => 'Choose a brokerage first.', 'ar' => 'اختر شركة أولاً.'],
        'saved' => ['en' => 'Saved', 'ar' => 'تم الحفظ'],
        'deleted' => ['en' => 'Deleted', 'ar' => 'تم الحذف'],
        'confirm_delete' => ['en' => 'Delete this? This cannot be undone.', 'ar' => 'حذف هذا؟ لا يمكن التراجع.'],
        'csrf' => ['en' => 'Your session expired. Reload the page and try again.', 'ar' => 'انتهت الجلسة. أعد تحميل الصفحة وحاول مرة أخرى.'],
        'out_of_window' => ['en' => 'This lead has not written in 24 hours. Send a template instead.', 'ar' => 'لم يكتب هذا العميل منذ ٢٤ ساعة. أرسل قالباً بدلاً من ذلك.'],
        'send_failed' => ['en' => 'The provider refused the message', 'ar' => 'رفض المزود الرسالة'],
        'connected' => ['en' => 'Connected', 'ar' => 'متصل'],
        'not_connected' => ['en' => 'Not connected', 'ar' => 'غير متصل'],
        'ai_model' => ['en' => 'AI model', 'ar' => 'موديل الذكاء الاصطناعي'],
        'handoff' => ['en' => 'Handoff', 'ar' => 'تحويل'],
        'won' => ['en' => 'Won', 'ar' => 'تم البيع'],
        'lost' => ['en' => 'Lost', 'ar' => 'خسرناه'],
    ];
}
