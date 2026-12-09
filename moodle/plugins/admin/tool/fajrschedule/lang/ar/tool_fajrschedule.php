<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Language strings (Arabic) for the Live class schedule tool.
 *
 * @package   tool_fajrschedule
 * @copyright 2026 Fajr Center
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['allgroupshaveclasses'] = 'لكل مجموعة في هذا المقرر حصص مباشرة بالفعل. أنشئ مجموعة جديدة أولًا، أو غيّر أوقات الحصص الموجودة من تبويب «تغيير الأوقات».';
$string['anothercourse'] = 'اختيار مقرر آخر';
$string['applied'] = 'تم. حُفظت أوقات {$a} حصة مباشرة.';
$string['applychanges'] = 'تطبيق {$a} تغيير';
$string['applymembers'] = 'إضافة الطلاب إلى المجموعات';
$string['backtocourse'] = 'العودة إلى الجدول';
$string['choosecourse'] = 'المقرر';
$string['confirmapply'] = 'ستحصل {$a} حصة مباشرة على الأوقات الجديدة الظاهرة أعلاه. راجعها ثم طبّق.';
$string['confirmcreate'] = 'ستُنشأ {$a->count} حصة مباشرة للمجموعة {$a->group}.';
$string['confirmmembers'] = 'سيُوضع {$a->students} طالب في {$a->groups} مجموعة.';
$string['copiedfrom'] = 'منسوخة من';
$string['copyfrom'] = 'نسخ الحصص من';
$string['copyfrom_help'] = 'مجموعة الحصص التي تُنسخ. الغالب أن تكون الحصص الأساسية، وهي غير المقيّدة بأي مجموعة. ويمكنك أيضًا نسخ حصص مجموعة أخرى.';
$string['createclasses'] = 'إنشاء {$a} حصة';
$string['createclassesnow'] = 'إنشاء حصصهم الآن';
$string['csverror_baddate'] = 'السطر {$a->line}: «{$a->value}» ليس تاريخًا ووقتًا صحيحين. استعمل الصيغة 2026-12-01 19:00، أو اختر صيغة التاريخ المطابقة.';
$string['csverror_duplicatecmid'] = 'السطر {$a->line}: الحصة {$a->value} مكررة في الملف.';
$string['csverror_emptyfile'] = 'الملف فارغ.';
$string['csverror_missingcolumns'] = 'يحتاج الملف إلى عمود «cmid» وإلى أحد العمودين «opens» أو «closes». استعمل النموذج الذي تنزّله من الصفحة.';
$string['csverror_unknowncmid'] = 'السطر {$a->line}: «{$a->value}» ليست حصة مباشرة في هذا المقرر.';
$string['csvfile'] = 'ملف الجدول (CSV)';
$string['currentcloses'] = 'الإغلاق الحالي';
$string['currentopens'] = 'الفتح الحالي';
$string['currentschedule'] = 'الجدول الحالي';
$string['dateformat'] = 'صيغة التاريخ في الملف';
$string['dateformat_dmy'] = 'اليوم أولًا: 01/12/2026 19:00';
$string['dateformat_help'] = 'يكتب النموذج المنزَّل التواريخ هكذا: 2026-12-01 19:00. إذا فتحتَ الملف في Excel وحفظتَه فغيّر شكل التواريخ، فاختر الصيغة المطابقة لما تراه الآن.';
$string['dateformat_iso'] = 'السنة أولًا: 2026-12-01 19:00';
$string['dateformat_mdy'] = 'الشهر أولًا: 12/01/2026 7:00 PM';
$string['deleteapply'] = 'حذف {$a} حصة';
$string['deleteconfirm'] = 'ستحذف {$a} حصة مباشرة من هذا المقرر، ويُحذف مع كل حصة حدثها في التقويم ورابط الانضمام إليها.';
$string['deleted'] = 'تم حذف {$a} حصة مباشرة.';
$string['deletefailed'] = 'تعذّر حذف: {$a}';
$string['deleteheading'] = 'حذف حصص مباشرة';
$string['deletenoneselected'] = 'حدّد حصة واحدة على الأقل أولًا.';
$string['deletenote'] = 'التسجيلات الموجودة لا تُحذف من خادم BigBlueButton. وإن كانت سلة المحذوفات مفعّلة فيمكن استرجاع الحصة المحذوفة منها، وقد يُكمل مودل إزالتها في الخلفية.';
$string['deleteorphans'] = 'حذف حصص المجموعات المحذوفة ({$a})';
$string['deleterow'] = 'حذف';
$string['deleteselected'] = 'حذف الحصص المحددة';
$string['downloadtemplate'] = 'تنزيل نموذج الجدول';
$string['editrow'] = 'تعديل الأوقات';
$string['editrowheading'] = 'أوقات الحصة: {$a}';
$string['error_closingbeforeopening'] = 'الإغلاق ليس بعد الفتح';
$string['error_closingwithoutopening'] = 'وقت الإغلاق يحتاج إلى وقت فتح';
$string['errorcreatefailed'] = 'تعذّر إنشاء الحصص: {$a} حُذفت أي نسخ أُنشئت قبل حدوث المشكلة. راجع صفحة المقرر قبل أن تحاول مجددًا.';
$string['errorduplicate'] = 'تعذّر على موودل نسخ الحصة المباشرة «{$a}».';
$string['errorgrace'] = 'أدخل رقمًا بين 0 و240.';
$string['errorgrouphasclasses'] = 'لهذه المجموعة حصص مباشرة بالفعل. لتغيير أوقاتها استعمل تبويب «تغيير الأوقات» واختر المجموعة.';
$string['errormembers_badmode'] = 'اختر ما تريد فعله بالطلاب.';
$string['errormembers_nameexists'] = 'توجد مجموعة بهذا الاسم. اخترها من «مجموعة موجودة»، أو استعمل اسمًا آخر.';
$string['errormembers_nogroup'] = 'اختر مجموعة موجودة.';
$string['errormembers_noname'] = 'اكتب اسمًا للمجموعة الجديدة.';
$string['errormembers_nostudents'] = 'اختر طالبًا واحدًا على الأقل.';
$string['errorminutes'] = 'أدخل رقمًا بين 5 و600.';
$string['errormoveclass'] = 'اختر حصة من القائمة.';
$string['errornoavailability'] = 'خاصية «تقييد الوصول» أو قاعدتها «تقييد بمجموعة» معطّلة في الموقع (إدارة الموقع > الميزات المتقدمة > تفعيل الوصول المقيّد؛ الإضافات > قيود التوفر)، فلا يمكن تقييد حصة بمجموعة. فعّلها أولًا.';
$string['errornocapability'] = 'ليس لك صلاحية نسخ الأنشطة في هذا المقرر.';
$string['errornoday'] = 'اختر يومًا واحدًا على الأقل.';
$string['errornogroup'] = 'هذه المجموعة لم تعد موجودة في المقرر.';
$string['errornotemplates'] = 'لا توجد حصص مباشرة في المصدر المختار لتُنسخ.';
$string['errornotenrolled'] = '{$a} ليس طالبًا نشطًا في هذا المقرر، فلم يُحفظ شيء.';
$string['errorrowgone'] = 'هذه الحصة لم تعد موجودة.';
$string['errorsinplan'] = 'في الجدول أخطاء، فلم يُحفظ شيء.';
$string['errorskipdates'] = 'هذه ليست تواريخ صحيحة (اكتب مثل 2026-12-25): {$a}';
$string['errortemplategone'] = 'الحصة المباشرة {$a} لم تعد في المقرر. ابدأ من جديد.';
$string['errortime'] = 'أدخل وقتًا مثل 19:00.';
$string['everyone'] = 'الجميع';
$string['fajrschedule:manage'] = 'ضبط أوقات فتح وإغلاق الحصص المباشرة دفعة واحدة';
$string['firstclass'] = 'أول حصة';
$string['fixerrors'] = 'صحّح المشكلات أعلاه وحاول مجددًا. لم يتغيّر شيء.';
$string['forgroup'] = 'المجموعة';
$string['forgroup_help'] = 'تظهر هنا المجموعات التي ليس لها حصص مباشرة بعد. للطالب الخاص أنشئ مجموعة تضمّه وحده، ثم اخترها هنا.';
$string['grace'] = 'إبقاء الرابط مفتوحًا بعد انتهاء الحصة (دقائق)';
$string['grace_help'] = 'يُغلق رابط الانضمام عند نهاية الحصة مضافًا إليها هذه الدقائق. بعدها لا يستطيع أحد دخول الغرفة، فلا يقع الطالب في حصة منتهية. ولا يُخرَج من كان داخلها.';
$string['groupcreated'] = 'تم. أُنشئت {$a->count} حصة مباشرة للمجموعة {$a->group}.';
$string['groupcreated_next'] = 'تأكّد من النتيجة بطالب تجريبي داخل المجموعة وآخر خارجها. الطالب الخارج عن المجموعة يجب ألا يرى هذه الحصص إطلاقًا.';
$string['groupexisting'] = 'مجموعة موجودة';
$string['groupmembers'] = 'الأعضاء';
$string['groupnew'] = 'مجموعة جديدة';
$string['intro'] = 'اضبط وقت فتح كل حصة مباشرة ووقت إغلاقها. لا يعمل رابط الانضمام إلا بين الوقتين، وتتبعهما بطاقة «الحصة القادمة» في لوحة الطالب.';
$string['lastclass'] = 'آخر حصة';
$string['liveclass'] = 'الحصة المباشرة';
$string['managemembers'] = 'إدارة الأعضاء';
$string['megroup'] = 'مجموعة موجودة (للخيار «مجموعة موجودة»)';
$string['mehidden'] = 'إخفاء المجموعات الجديدة عن بقية الطلاب';
$string['mehidden_desc'] = 'يُستحسن إذا سمّيتَ المجموعات بأسماء الطلاب: فلا يرى الطلاب الآخرون هذه المجموعات ولا أسماءها ولا أعضاءها.';
$string['membersadded'] = 'تم. وُضع {$a->added} طالب في مجموعات، وأُنشئت {$a->created} مجموعة جديدة.';
$string['membersnext'] = 'الخطوة التالية: أنشئ حصص المجموعة الجديدة من تبويب «حصص المجموعات».';
$string['memode'] = 'وضع الطلاب المختارين في';
$string['memode_each'] = 'مجموعة جديدة لكل طالب باسمه';
$string['memode_existing'] = 'مجموعة موجودة';
$string['memode_one'] = 'مجموعة جديدة واحدة لهم جميعًا';
$string['mename'] = 'اسم المجموعة الجديدة (للخيار «مجموعة جديدة واحدة»)';
$string['minutes'] = 'مدة الحصة (بالدقائق)';
$string['modelclasses'] = 'الحصص الأساسية (غير المقيّدة بمجموعة)';
$string['moveclass'] = 'الحصة المراد نقلها';
$string['movemode'] = 'ما الذي يتحرك';
$string['movemode_following'] = 'هذه الحصة وكل ما بعدها بنفس عدد الأيام';
$string['movemode_help'] = '«هذه الحصة فقط» تغيّر الحصة المختارة وحدها. والخيار الآخر يحرّك معها كل الحصص التي بعدها في المجموعة نفسها بنفس عدد الأيام فقط، وتبقى ساعاتها كما هي. فإذا أجّلتَ حصة إلى الغد تأجّل الباقي يومًا بساعاته المعتادة. ولتغيير ساعة حصة بعينها عدّلها يدويًا. والحصص التي ليس لها وقت فتح تُترك، وتحتفظ كل حصة بمدتها.';
$string['movemode_one'] = 'هذه الحصة فقط';
$string['movenewopening'] = 'وقت الفتح الجديد';
$string['movenewopening_help'] = 'وقت البدء الجديد للحصة المختارة. يجوز أن يكون في الماضي، ويجوز أن تختلف ساعته عمّا كان. ويتحرك معه وقت الإغلاق فتبقى مدة الحصة كما هي.';
$string['movenobasis'] = 'الحصة المختارة ليس لها وقت فتح، فلا يوجد تاريخ يُحسب منه التأجيل. تغيّرت هذه الحصة وحدها وتُركت الحصص التالية كما هي.';
$string['movenoclasses'] = 'ليس في هذه المجموعة حصص مباشرة.';
$string['movewhose'] = 'حصص من';
$string['navtitle'] = 'جدول الحصص';
$string['newclassname'] = 'اسم الحصة الجديدة';
$string['newcloses'] = 'سيُغلق';
$string['newopens'] = 'سيُفتح';
$string['nocourses'] = 'لا يوجد مقرر فيه حصة مباشرة (BigBlueButton) بعد.';
$string['nogroups'] = 'لا توجد مجموعات في هذا المقرر بعد. أنشئها من المشاركون > المجموعات وأضف إليها الطلاب، ثم ارجع إلى هنا.';
$string['nosessions'] = 'ليس في هذا المقرر أي نشاط حصة مباشرة (BigBlueButton).';
$string['nosources'] = 'لا توجد حصة مباشرة تُنسخ منها.';
$string['nostudentswithoutgroup'] = 'كل طلاب هذا المقرر في مجموعات بالفعل.';
$string['nothingtochange'] = 'لا شيء يتغيّر: الأوقات مطابقة لما طلبتَه.';
$string['notplaced'] = '{$a} حصة لم تجد موعدًا ضمن نطاق البحث فتُركت بلا وقت.';
$string['notset'] = 'غير مضبوط';
$string['numclasses'] = '{$a} حصة مباشرة';
$string['opencourse'] = 'فتح المقرر';
$string['optioncsv'] = 'التعديل في ملف جدول';
$string['optioncsv_desc'] = 'نزّل النموذج واملأ عمودَي «opens» و«closes» (اترك الخلية فارغة لإبقاء الوقت كما هو، أو اكتب - لإزالته)، ثم احفظه بصيغة CSV وارفعه. لا تغيّر عمود «cmid».';
$string['optionmove'] = 'نقل حصة (وتأجيل ما بعدها)';
$string['optionmove_desc'] = 'أعطِ حصة مباشرة واحدة تاريخًا ووقتًا جديدين ولو كانت قد فاتت. ويمكنك أيضًا تحريك كل الحصص التالية في المجموعة نفسها بنفس عدد الأيام (دون تغيير ساعاتها)، وهذا هو تأجيل بقية المقرر.';
$string['optionpattern'] = 'إنشاء من نمط أسبوعي';
$string['optionpattern_desc'] = 'للحصص التي تتكرر كل أسبوع. تُعطى الحصص المباشرة تواريخ متتالية بحسب ترتيبها في صفحة المقرر.';
$string['orphannotice'] = '{$a} حصة تابعة لمجموعة محذوفة، فلا يراها الطلاب. يمكنك حذفها.';
$string['othersuntouched'] = '{$a} حصة أخرى في هذا المقرر لن تتأثر.';
$string['plannotfound'] = 'انتهت صلاحية هذه المعاينة. أنشئ الجدول من جديد.';
$string['pluginname'] = 'جدول الحصص المباشرة';
$string['previewchanges'] = 'معاينة التغييرات';
$string['previewcreate'] = 'معاينة الحصص الجديدة';
$string['previewcreate_note'] = 'تحتفظ كل نسخة بإعدادات الأصل، وتأخذ غرفة خاصة بها، وتظهر للطلاب، وتُخفى عن كل من هو خارج المجموعة. يستغرق نسخ كل حصة بضع ثوانٍ.';
$string['previewcreateheading'] = 'حصص مباشرة جديدة للمجموعة {$a}';
$string['previewheading'] = 'راجع التغييرات';
$string['previewmembersheading'] = 'راجع قبل الحفظ';
$string['privacy:metadata'] = 'تغيّر أداة جدول الحصص المباشرة الحصص نفسها (أوقاتها والنسخ التي تُنشأ للمجموعات) ولا تخزّن أي بيانات شخصية.';
$string['rowactions'] = 'إجراءات';
$string['rowsaved'] = 'حُفظت أوقات «{$a}».';
$string['saverowtimes'] = 'حفظ الأوقات';
$string['scope'] = 'تغيير أوقات';
$string['scope_all'] = 'كل الحصص المباشرة ({$a})';
$string['scope_group'] = 'المجموعة: {$a->group} ({$a->count})';
$string['scope_help'] = 'إذا كانت بعض الحصص تتبع مجموعات، فاختر الحصص التي تأخذ الأوقات الجديدة: كلها، أو الحصص الأساسية فقط (غير المقيّدة بمجموعة)، أو حصص مجموعة واحدة.';
$string['scope_master'] = 'الحصص الأساسية غير المقيّدة بمجموعة ({$a})';
$string['sectiongroup'] = 'إنشاء حصص مباشرة لمجموعة';
$string['sectiongroup_desc'] = 'بخطوة واحدة: تُنسخ كل حصة من المجموعة المختارة للمجموعة الجديدة، وتُقيَّد بها (فلا يراها الطلاب خارجها إطلاقًا)، وتأخذ أوقاتها الخاصة. وتأخذ كل نسخة غرفة مستقلة.';
$string['sectionmembers'] = 'إضافة طلاب إلى مجموعات';
$string['sectionmembers_desc'] = 'الطلاب المسجَّلون في هذا المقرر وليسوا في أي مجموعة بعد. اختر بعضهم ثم ضعهم في مجموعة موجودة أو في مجموعة جديدة واحدة، أو أنشئ لكل طالب مجموعة جديدة باسمه.';
$string['sectiontimes'] = 'تغيير أوقات الحصص الموجودة';
$string['sectiontimes_desc'] = 'للحصص الموجودة فعلًا. وإن كان بعضها يتبع مجموعات فيمكنك اختيار الحصص التي تتغيّر.';
$string['setschedule'] = 'الأوقات';
$string['setschedule_desc'] = 'أعطِ الحصص الجديدة أوقات فتح وإغلاق من نمط أسبوعي';
$string['showclasses'] = 'عرض الحصص';
$string['showwhich'] = 'عرض حصص';
$string['skipdates'] = 'تواريخ بلا حصص';
$string['skipdates_help'] = 'تاريخ واحد في كل سطر بصيغة 2026-12-25 (إجازات أو فترات توقف). تُتجاوز هذه الأيام.';
$string['source_master'] = 'الحصص الأساسية غير المقيّدة بمجموعة ({$a})';
$string['startdate'] = 'أول تاريخ يُستعمل';
$string['starttime'] = 'وقت بدء الحصة';
$string['starttime_help'] = 'وقت بدء الحصة وفتح الغرفة، مثل 19:00. يستطيع المعلمون والطلاب دخول الغرفة من هذا الوقت.';
$string['statuschange'] = 'سيتغيّر';
$string['statusunchanged'] = 'بلا تغيير';
$string['student'] = 'الطالب';
$string['studentsshown'] = 'يُعرض أول {$a->shown} من {$a->total} طالبًا بلا مجموعة.';
$string['summary'] = 'في هذا المقرر {$a->total} حصة مباشرة، منها {$a->unscheduled} بلا وقت فتح.';
$string['tab_groupclasses'] = 'حصص المجموعات';
$string['tab_members'] = 'الطلاب والمجموعات';
$string['tab_move'] = 'نقل وتأجيل';
$string['tab_schedule'] = 'الجدول';
$string['tab_times'] = 'تغيير الأوقات';
$string['timezonenote'] = 'الأوقات بحسب منطقتك الزمنية: {$a}';
$string['unknowngroup'] = '(مجموعة محذوفة)';
$string['weekdays'] = 'أيام الحصص';
$string['which'] = 'يُطبَّق على';
$string['which_all'] = 'كل الحصص المباشرة (استبدال الأوقات الحالية)';
$string['which_unscheduled'] = 'الحصص التي ليس لها وقت فتح فقط';
$string['withouttime'] = 'بلا موعد';
