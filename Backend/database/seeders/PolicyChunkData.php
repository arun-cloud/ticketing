<?php

namespace Database\Seeders;

/**
 * Static seed data for policy document chunks.
 *
 * These chunks are verbatim Arabic text from the two source documents:
 * - Admissions & Registration FAQ (docx)
 * - Academic Affairs Guide (pdf)
 *
 * Used by the chatbot:ingest-policy command to populate content_chunks.
 */
class PolicyChunkData
{
    /**
     * @return array<int, array{chunk_id: string, source_type: string, title: string, chunk_text: string, metadata: array}>
     */
    public static function getChunks(): array
    {
        return [
            // ========================================================================
            // Document 1 — Admissions & Registration FAQ (source_type: policy_faq)
            // ========================================================================
            [
                'chunk_id' => 'faq_admission_timing',
                'source_type' => 'policy_faq',
                'title' => 'Admission period timing and how to apply',
                'chunk_text' => "متى تبدأ فترة القبول، وكيف يمكنني التقديم؟ يتم الإعلان عن فترة القبول في موقع الكلية الرسمي لكلية ابن سينا الأهلية وعبر وسائل التواصل الاجتماعي. يتم التقديم حضوريًا أو عبر الموقع الرسمي للكلية أو عبر البريد الإلكتروني registration@ibnsina.edu.sa",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_programs_offered',
                'source_type' => 'policy_faq',
                'title' => 'Programs offered at Ibn Sina National College',
                'chunk_text' => "ما هي البرامج التي يتم تقديمها في كلية ابن سينا الأهلية؟ برامج البكالوريوس: برنامج الطب البشري، برنامج طب وجراحة الأسنان، برنامج دكتور صيدلي، برنامج التمريض. برامج الدراسات العليا: ماجستير الصيدلة الإكلينيكية، ماجستير التيقظ الدوائي والبحوث السريرية، ماجستير إصلاح أسنان، ماجستير أمراض وجراحة اللثة، ماجستير طب أسنان الأسرة.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_transfer_students',
                'source_type' => 'policy_faq',
                'title' => 'Transfer students from other universities',
                'chunk_text' => "هل يمكن للطلبة الانتقال من جامعات أخرى إلى كلية ابن سينا الأهلية؟ نعم، يتم قبول الطلاب المحولين بناءً على تطابق شروط التحويل وتوافر المقاعد وفقًا لسياسة التحويل الخاصة بالكلية. للمحولين من جامعات أخرى: يجب أن يكون المقرر الذي درسه الطالب مطابقًا في مفرداته لمقررات الكلية. يتم معادلة المقرر الذي حصل فيه الطالب على تقدير 75% فأعلى. تتم عملية المعادلة أثناء عملية التسجيل، ولا يمكن معادلة أي مقرر بعد انتهاء عملية التسجيل.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_admission_requirements',
                'source_type' => 'policy_faq',
                'title' => 'General admission requirements, required documents, and weighted percentage minimums',
                'chunk_text' => "ما هي متطلبات وشروط القبول العامة؟ ما هي الأوراق والمستندات المطلوبة للتسجيل والقبول؟ لخريجي البكالوريوس: أن تكون الثانوية العامة علمي. بطاقة الهوية أو الإقامة سارية المفعول. شهادة الثانوية العامة. اجتياز اختبار القدرات والتحصيلي. تطابق النسبة الموزونة حسب البرنامج المطلوب: الطب البشري: ألا تقل درجة التحصيلي عن 70% والموزونة عن 75%. طب وجراحة الأسنان: ألا تقل النسبة الموزونة عن 70%. دكتور صيدلي: ألا تقل النسبة الموزونة عن 65%. التمريض: ألا تقل النسبة الموزونة عن 60%. شروط المعدل التراكمي لكل برنامج (من مقياس 4 / من مقياس 5): الطب البشري 3.30/4. طب وجراحة الأسنان 2.75/3.75. دكتور صيدلي 2.75/3.75. التمريض 2.75/3.50. الأوراق المطلوبة للتقديم: شهادة الثانوية العامة، بطاقة الهوية أو الإقامة، نتائج اختبار القدرات والتحصيلي، صور شخصية.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_fees_and_duration',
                'source_type' => 'policy_faq',
                'title' => 'Registration fees, tuition fees, and program duration',
                'chunk_text' => "كم قيمة رسوم التسجيل والرسوم الدراسية والمدة الدراسية؟ رسوم التسجيل لبرنامج (الطب البشري، طب وجراحة الأسنان، دكتور صيدلي) 3000 ريال غير مستردة. رسوم التسجيل لبرنامج (التمريض) 2000 ريال غير مستردة. جدول الرسوم الدراسية السنوية والمدة الدراسية لبرامج البكالوريوس: الطب البشري: 7 سنوات دراسية، 70000 ريال للسنة الدراسية. طب وجراحة الأسنان: 7 سنوات دراسية، 70000 ريال للسنة الدراسية. دكتور صيدلي: 6 سنوات دراسية، 60000 ريال للسنة الدراسية. التمريض: 5 سنوات دراسية، 50000 ريال للسنة الدراسية. جدول الرسوم الدراسية لبرامج الدراسات العليا: الصيدلة الإكلينيكية: سنتان ونصف، 150 ألف ريال للثلاث فصول الأولى و120 ألف ريال للفصلين الأخيرين (فترة الامتياز). التيقظ الدوائي والبحوث السريرية: سنتان، 80 ألف ريال للسنة الواحدة. إصلاح أسنان: 3 سنوات دراسية، 140 ألف ريال للسنة الواحدة. طب أسنان الأسرة: 3 سنوات دراسية، 140 ألف ريال للسنة الواحدة. أمراض وجراحة اللثة: 3 سنوات دراسية، 140 ألف ريال للسنة الواحدة.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_financial_aid',
                'source_type' => 'policy_faq',
                'title' => 'Scholarships and financial aid availability',
                'chunk_text' => "هل توفر الكلية منحًا كاملة أو جزئية أو بعض الحلول المالية؟ لا توجد في الكلية منح دراسية، ويتوفر فقط تمويل مسلك الراجحي التعليمي للبرامج التالية: برنامج دكتور صيدلي، برنامج التمريض، ماجستير الصيدلة الإكلينيكية.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_international_students',
                'source_type' => 'policy_faq',
                'title' => 'Alternative admission test for international students',
                'chunk_text' => "هل يوجد اختبار بديل للقدرات والتحصيلي للطلاب الدوليين؟ نعم، يوجد اختبار السات كبديل لاختبار القدرات، لكن اختبار التحصيلي يبقى شرطًا أساسيًا للقبول.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_student_housing',
                'source_type' => 'policy_faq',
                'title' => 'Student housing availability',
                'chunk_text' => "هل يوجد سكن لطلاب الكلية؟ نعم، يوجد سكن للطالبات فقط.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_accreditation',
                'source_type' => 'policy_faq',
                'title' => 'Academic accreditation status (NCAAA)',
                'chunk_text' => "هل الكلية حاصلة على الاعتماد الأكاديمي؟ حصلت كلية ابن سينا الأهلية للعلوم الطبية على الاعتماد الأكاديمي المؤسسي من الهيئة الوطنية للتقويم والاعتماد الأكاديمي (NCAAA) نتيجة لجهود بذلتها الكلية خلال السنوات الماضية ومواكبتها للتقدم العلمي بتطوير برامج التعليم واستخدام أحدث الأساليب للنهوض بهذا القطاع بشكل عام.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],
            [
                'chunk_id' => 'faq_summer_transfer_semester',
                'source_type' => 'policy_faq',
                'title' => 'Summer semester for transfer students moving to year two',
                'chunk_text' => "هل يتوفر فصل صيفي للطلبة المحولين الراغبين في الانتقال إلى السنة الثانية؟ نعم، يتوفر فصل صيفي مخصص للطلبة المحولين الراغبين في الانتقال إلى السنة الثانية، وذلك لاجتياز المواد المتبقية من السنة الأولى بعد معادلة المواد. تكون مدة الدراسة شهرًا واحدًا بنظام التعليم عن بعد، بينما تتطلب الاختبارات النصفية والنهائية الحضور إلى مقر الكلية.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/admissions_faqs.docx',
                    'file_type' => 'docx',
                ],
            ],

            // ========================================================================
            // Document 2 — Academic Affairs Guide (source_type: policy_academic)
            // ========================================================================
            [
                'chunk_id' => 'academic_dept_overview',
                'source_type' => 'policy_academic',
                'title' => 'Academic Affairs department mission and role',
                'chunk_text' => "إدارة الشؤون الأكاديمية بكلية ابن سينا الأهلية للعلوم الطبية تكمن أولويتها القصوى في دعم جهود الطالب للحصول على أفضل الفرص في الكلية وتحقيق التفوق والتميز في البرامج التي يختارونها، وتسعى جاهدة لتقديم كل ما يمكن تقديمه من توجيه ومساعدة لخلق بيئة تعليمية محفزة للطالب والحفاظ عليها. الرسالة: السعي لخلق بيئة تعليمية محفزة للطالب في كلية ابن سينا الأهلية للعلوم الطبية للتميز في تطلعاتهم. من أهداف ومهام الإدارة: متابعة عملية التسجيل وحل مشاكل الطالب أثناءها، متابعة الأداء الدراسي للطلبة وتقديم النصح والتوجيه، متابعة حضور الطالب والنظر في أعذار الغياب وإعداد قوائم الحرمان، وإعداد اللجان التابعة للشؤون الأكاديمية مثل لجنة الطلبة المتعثرين ولجنة الطلبة المتغيبين عن الاختبارات.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_student_responsibilities',
                'source_type' => 'policy_academic',
                'title' => 'Student responsibilities',
                'chunk_text' => "مسؤوليات الطالب: الاطلاع على الأنظمة واللوائح، الانتظام في الدراسة واحترام القواعد المتعلقة بسير المحاضرات وعدم التغيب عنها إلا بعذر مقبول وفقًا للأنظمة واللوائح، متابعة الإعلانات الأكاديمية عن طريق موقع الكلية أو اللوحات الإعلانية الرسمية داخل الكلية، وحمل البطاقة الجامعية وتقديمها للمختصين عند الطلب.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_course_registration',
                'source_type' => 'policy_academic',
                'title' => 'Course registration process',
                'chunk_text' => "تسجيل المقررات: يقوم الطالب بتسجيل المقررات في بداية كل فصل دراسي من خلال برنامج البانر، وذلك بالدخول إلى موقع الكلية واتباع خطوات التسجيل كما هو موضح في الموقع الإلكتروني. في حال وجود مشكلة في البوابة الإلكترونية، على الطالب التواصل مع قسم الدعم الفني عبر البريد الإلكتروني Support@ibnsina.edu.sa",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_warning_types',
                'source_type' => 'policy_academic',
                'title' => 'Types of academic warnings',
                'chunk_text' => "الإنذارات الأكاديمية نوعان: الإنذار الأكاديمي، وهو الإشعار الذي يوجه للطالب بسبب انخفاض المعدل التراكمي عن الحد الأدنى (2 من 5). الإنذار بالفصل، وهو الإشعار الذي يوجه للطالب بسبب الرسوب في المرحلة الدراسية.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_absence_rules',
                'source_type' => 'policy_academic',
                'title' => 'Attendance and absence rules',
                'chunk_text' => "قواعد الحضور والغياب: يعتبر الحد الأقصى للغياب لكل مقرر في الفصل الدراسي الواحد 25% من إجمالي عدد المحاضرات النظرية والعملية، ويتضمن هذا الحد أيضًا الأعذار المقبولة. يجب أخذ موافقة مسبقة من مجلس الكلية قبل المشاركة في المناسبات أو الأنشطة الرسمية التي تعدها الكلية وتقديم عذر عن الحضور؛ هذا الشرط لا يشمل فترات الامتحانات. يجب تقديم أعذار الغياب بكافة أنواعها لقسم الشؤون الأكاديمية.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_accepted_excuses',
                'source_type' => 'policy_academic',
                'title' => 'Accepted types of absence excuses',
                'chunk_text' => "ما هي الأعذار التي يمكن قبولها بصفة عامة؟ الأعذار القهرية: يجب على الطالب تقديم خطاب رسمي موضح فيه وصف الحالة كاملة، متضمنًا اسم الطالب وتاريخ الطلب والتوقيع، مع إرفاق جميع الوثائق المتعلقة بالطلب. وفاة الأقارب: يُعطى عذر لمدة ثلاثة أيام كحد أقصى بعد إحضار الأوراق الثبوتية اللازمة (شهادة الوفاة أو تصريح الدفن) وما يثبت درجة قرابة المتوفى؛ الأقارب المشمولون هم: الأم أو الأب، الزوج أو الزوجة، الابن أو الابنة، الأخ أو الأخت، الجد أو الجدة. حادث مرور: في حالة وقوع حادث مرور في نفس وقت ويوم الاختبار، يُرفق تقرير رسمي ومصدق من المرور أو نجم. منصة صحتي: تُقبل الإجازات المرضية من منصة صحتي فقط ولا يُقبل غير ذلك. في حال تقديم عذر مزور، يتم تحويل الطالب للجنة المنظمة لسلوك الطلبة.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_excuse_submission_process',
                'source_type' => 'policy_academic',
                'title' => 'Process for submitting absence excuses for exams',
                'chunk_text' => "آلية تقديم أعذار الغياب عن الاختبارات الفصلية والنهائية: يتقدم الطالب بأعذار الغياب عن الاختبارات الفصلية والنهائية حضوريًا إلى مكتب الشؤون الأكاديمية خلال ثلاثة أيام من تاريخ الغياب، ولا تُقبل أي وسيلة غير ذلك. يتم عرض الأعذار المنطبقة الشروط على اللجنة لاعتماد قرار قبولها أو رفضها، ويُعد قرار اللجنة نافذًا ولا يمكن الرجوع فيه إلا بعرضه على اللجنة مرة أخرى. يتم تبليغ الطلبة بقرار قبول أو رفض عذر الغياب عن الاختبارات عبر البريد الإلكتروني الجامعي.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_warning_deprivation_thresholds',
                'source_type' => 'policy_academic',
                'title' => 'Absence percentage thresholds for warnings and deprivation',
                'chunk_text' => "الإنذارات والحرمان بحسب نسبة الغياب: 15% إنذار أول، 20% إنذار ثانٍ، 25% إنذار ثالث، 30% حرمان. عند الوصول لنسبة الحرمان (30%) سيغلق النظام، ويُطبق الحرمان في المقرر ومن دخول الاختبار النهائي. يُحتسب الغياب من اليوم الأول من الفصل الدراسي إلى آخر يوم قبل الاختبارات النهائية. ما يترتب على تجاوز نسبة الغياب: الحرمان من المقرر، الحرمان من دخول الاختبار النهائي، وتدني المعدل التراكمي.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_retake_general_rules',
                'source_type' => 'policy_academic',
                'title' => 'General rules for retake exams (Medicine, Dentistry)',
                'chunk_text' => "القواعد التنفيذية لاختبار الإعادة (الطب البشري - طب الأسنان) - القواعد العامة: يجب على الطالب الانتهاء من كافة متطلبات السنة التأسيسية (المرحلة الأولى) قبل الانتقال إلى المرحلة التي تليها. لا يُسمح بحمل أي مقرر من مقررات المرحلة الأولى إلى المرحلة التي تليها، ويُستثنى من ذلك مقررا اللغة العربية والأخلاق الإسلامية. في حالة الرسوب، ستكون الدرجة القصوى لاختبار الإعادة هي 60% من الدرجة الكلية. يجب على الطالب الانتهاء من هذه المرحلة الدراسية خلال سنتين كحد أقصى.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_retake_english_rule',
                'source_type' => 'policy_academic',
                'title' => 'Retake exam eligibility rule for English courses',
                'chunk_text' => "قواعد اختبار الإعادة الخاصة بمقررات اللغة الإنجليزية: إذا حصل الطالب على درجة 50% فأكثر من الدرجة المجمعة لمقرر اللغة الإنجليزية، يُسمح له بدخول اختبار الإعادة، كما تتاح له فرصة التسجيل في الترم الصيفي إن رغب بذلك. أما إذا كانت الدرجة أقل من 50% من الدرجة المجمعة لمقرر اللغة الإنجليزية، فلا يحق للطالب دخول اختبار الإعادة، ولا يُسمح له بالتسجيل في الترم الصيفي، بل عليه إعادة المادة خلال العام الأكاديمي التالي.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_retake_medicine_dentistry_foundation',
                'source_type' => 'policy_academic',
                'title' => 'Retake exam eligibility for Medicine/Dentistry foundation year',
                'chunk_text' => "قواعد دخول اختبار الإعادة لبرنامج الطب البشري وطب الأسنان - سنة التأسيس: يُسمح للطالب بالجلوس في اختبار الإعادة إذا رسب في 4 مقررات أو أقل من المقررات التالية خلال العام الدراسي: ENGLISH FOR ACADEMIC PURPOSES-1، ENGLISH FOR ACADEMIC PURPOSES-2، MEDICAL TERMINOLOGY، MEDICAL PHYSICS، CHEMISTRY FOR HEALTH SCIENCES، CELL BIOLOGY AND GENETICS. تُستثنى المقررات العامة التالية من العدد المسموح به لدخول اختبار الإعادة: STUDY SKILLS، COMMUNICATION SKILLS، ARABIC LANGUAGE، ISLAMIC ETHICS، INFORMATION TECHNOLOGY FOR HEALTH SCIENCES. يُرجى العلم بأنه لا يوجد اختبار إعادة لجميع المستويات لبرنامجي التمريض ودكتور الصيدلة.",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
            [
                'chunk_id' => 'academic_contact',
                'source_type' => 'policy_academic',
                'title' => 'Academic Affairs office contact information',
                'chunk_text' => "للتواصل مع مكتب إدارة الشؤون الأكاديمية: يقع المكتب في الدور الأول. البريد الإلكتروني: academicaffairs@ibnsina.edu.sa",
                'metadata' => [
                    'download_url' => 'https://ibnsina.edu.sa/wp-content/uploads/2026/07/Academic-Affairs2027.pdf',
                    'file_type' => 'pdf',
                ],
            ],
        ];
    }
}
