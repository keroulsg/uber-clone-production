#!/usr/bin/env python3
"""Second pass: strings the first map could not reach (runtime-built text)."""
import sys
SRC, DST = sys.argv[1], sys.argv[2]
s = open(SRC, encoding='utf-8').read()
R = [
 ('Z.getHours()<12?"Good morning":Z.getHours()<18?"Good afternoon":"Good evening"',
  'Z.getHours()<12?"صباح الخير":Z.getHours()<18?"مساء الخير":"مساء الخير"'),
 ('title:`${X}, Admin`', 'title:`${X}، أدمن`'),
 ('new Intl.DateTimeFormat("en-US",{dateStyle:"medium",timeStyle:"short"})',
  'new Intl.DateTimeFormat("ar-EG",{dateStyle:"medium",timeStyle:"short"})'),
 ('toLocaleDateString("en-GB")', 'toLocaleDateString("ar-EG")'),
 ('t?"Hide password":"Show password"', 't?"إخفاء كلمة السر":"إظهار كلمة السر"'),
 ('children:["New to ",l0,"?"]', 'children:["جديد على ",l0,"؟"]'),
 ('"Welcome back!"', '"أهلًا بيك تاني"'),
 ('"Loading dashboard..."', '"بيحمّل الرئيسية..."'),
]
for a, b in R:
    n = s.count(a)
    s = s.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:60])
open(DST, 'w', encoding='utf-8').write(s)
print('bytes', len(s.encode()))

# --- settings page: prefer the Arabic label/description the API already sends ---
S = open(DST, encoding='utf-8').read()
P = [
 ('children:[M.label,O.length>0', 'children:[M.label_ar||M.label,O.length>0'),
 ('M.description&&i.jsx(Bo,{children:M.description}),M.label_ar&&i.jsx("p",{className:"text-xs text-muted-foreground",dir:"rtl",children:M.label_ar})',
  '(M.description_ar||M.description)&&i.jsx(Bo,{children:M.description_ar||M.description})'),
 ('children:[F.label,F.unit?', 'children:[F.label_ar||F.label,F.unit?'),
 ('F.label_ar&&i.jsx("p",{className:"text-xs text-muted-foreground",dir:"rtl",children:F.label_ar}),', ''),
 ('F.description&&i.jsx("p",{className:"text-xs text-muted-foreground",children:F.description}),F.description_ar&&i.jsx("p",{className:"text-xs text-muted-foreground",dir:"rtl",children:F.description_ar})',
  '(F.description_ar||F.description)&&i.jsx("p",{className:"text-xs text-muted-foreground",children:F.description_ar||F.description})'),
 ('children:[l.label,l.label_ar?` · ${l.label_ar}`:""]', 'children:[l.label_ar||l.label]'),
 ('children:"default"', 'children:"افتراضي"'),
 ('" changed"', '" متغير"'),
]
for a, b in P:
    n = S.count(a); S = S.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:55])
open(DST, 'w', encoding='utf-8').write(S)
print('final bytes', len(S.encode()))

# --- strings my safe-context guard skips because a comparison sits next to them ---
S2 = open(DST, encoding='utf-8').read()
P2 = [
 ('children:["Default: ",String(F.default)]', 'children:["الافتراضي: ",String(F.default)]'),
]
for a, b in P2:
    n = S2.count(a); S2 = S2.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:45])
open(DST, 'w', encoding='utf-8').write(S2)

# --- settings header: drop the English twin of a paragraph that already has Arabic ---
S3 = open(DST, encoding='utf-8').read()
P3 = [
 ('i.jsx("p",{children:"These values used to be fixed in the code. Each one shows what reads it, so a change is never a guess."}),i.jsx("p",{className:"text-muted-foreground",dir:"rtl",children:',
  'i.jsx("p",{className:"text-muted-foreground",children:'),
 ('description:"Every decision the platform runs on. Changing one takes effect immediately, with no deploy."',
  'description:"كل قرار المنصة ماشية عليه. أي تغيير بيسري فورًا من غير أي نشر جديد."'),
]
for a, b in P3:
    n = S3.count(a); S3 = S3.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:50])
open(DST, 'w', encoding='utf-8').write(S3)

# --- intercity table: show the Arabic labels the API sends next to the English names ---
S4 = open(DST, encoding='utf-8').read()
P4 = [
 ('children:X.destination_name', 'children:X.destination_name_ar??X.destination_name'),
 ('children:((W=X.origin_area)==null?void 0:W.name)??((Y=X.originArea)==null?void 0:Y.name)',
  'children:X.origin_name_ar??((W=X.origin_area)==null?void 0:W.name)??((Y=X.originArea)==null?void 0:Y.name)'),
 ('children:((re=X.vehicle_type)==null?void 0:re.name)??((oe=X.vehicleType)==null?void 0:oe.name)',
  'children:X.vehicle_type_name_ar??((re=X.vehicle_type)==null?void 0:re.name)??((oe=X.vehicleType)==null?void 0:oe.name)'),
]
for a, b in P4:
    n = S4.count(a); S4 = S4.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:45])
open(DST, 'w', encoding='utf-8').write(S4)

# --- option lists: service areas and vehicle classes show their Arabic label ---
S5 = open(DST, encoding='utf-8').read()
n = S5.count('children:X.name},X.id)')
S5 = S5.replace('children:X.name},X.id)', 'children:X.name_ar??X.name},X.id)')
print('option lists patched', n)
open(DST, 'w', encoding='utf-8').write(S5)

# --- drivers table: a settlement column (read only, from SettlementSchedule) ---
S6 = open(DST, encoding='utf-8').read()
anchor = '{header:"المديونية",className:"hidden xl:table-cell",accessor:Je=>Nt(Number(Je.outstanding_debt??0))},'
add = ('{header:"متأخر",accessor:Je=>{const st=Je.settlement||{};'
       'return st.overdue?"متأخر":st.status==="paid"?"مسدد":st.status==="due"?"مستحق":"—"}},')
n = S6.count(anchor)
if n:
    S6 = S6.replace(anchor, anchor + add, 1)
print('settlement column inserted', n)
open(DST, 'w', encoding='utf-8').write(S6)

# --- feature flags screen: show the Arabic name/description/category the API sends ---
S7 = open(DST, encoding='utf-8').read()
P7 = [
 ('i.jsx("span",{className:"font-medium",children:T.name})', 'i.jsx("span",{className:"font-medium",children:T.name_ar??T.name})'),
 ('i.jsx("p",{className:"text-xs text-muted-foreground mt-0.5",children:T.description})',
  'i.jsx("p",{className:"text-xs text-muted-foreground mt-0.5",children:T.description_ar??T.description})'),
 ('E.category,i.jsx(Fr,{variant:"secondary",className:"ml-2 text-xs",children:E.features.length})',
  '(E.features[0]&&E.features[0].category_ar)??E.category,i.jsx(Fr,{variant:"secondary",className:"ml-2 text-xs",children:E.features.length})'),
]
for a, b in P7:
    n = S7.count(a); S7 = S7.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:50])
open(DST, 'w', encoding='utf-8').write(S7)

# --- words the identifier guard skips because they are single lowercase words ---
S8 = open(DST, encoding='utf-8').read()
P8 = [('children:"balanced"', 'children:"متوازن"')]
for a, b in P8:
    n = S8.count(a); S8 = S8.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:40])
open(DST, 'w', encoding='utf-8').write(S8)

# --- final pass: the strings that sit inside JSX arrays or short words the guard skipped ---
S9 = open(DST, encoding='utf-8').read()
P9 = [
 ('children:["Trial balance ",', 'children:["ميزان المراجعة ",'),
 ('{header:"Earnings",', '{header:"الأرباح",'),
 ('children:"Used count goes up once per booked ride, never twice for the same ride."',
  'children:"عدد الاستخدام بيزيد مرة واحدة لكل رحلة محجوزة، ومش مرتين لنفس الرحلة."'),
 (',i.jsx("span",{children:"to"})', ',i.jsx("span",{children:"إلى"})'),
 (',i.jsx("span",{children:"of"})', ',i.jsx("span",{children:"من"})'),
]
for a, b in P9:
    n = S9.count(a); S9 = S9.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:48])
open(DST, 'w', encoding='utf-8').write(S9)

# --- trial balance rows: Arabic label and type from the API ---
SA = open(DST, encoding='utf-8').read()
PA = [
 ('i.jsx("td",{className:"py-1",children:X.code})', 'i.jsx("td",{className:"py-1",children:X.label_ar??X.code})'),
 ('i.jsx("td",{children:X.type})', 'i.jsx("td",{children:X.type_ar??X.type})'),
]
for a, b in PA:
    n = SA.count(a); SA = SA.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:40])
open(DST, 'w', encoding='utf-8').write(SA)

# --- women and children screen: description and the window header ---
SB = open(DST, encoding='utf-8').read()
PB = [
 ('description:"Women\'s mode and rides a mother books for her child. Captains are approved here after the interview and document check, never by the captain herself."',
  'description:"وضع الستات والرحلات اللي الأم بتحجزها لطفلها. الكابتنات بيتوافق عليهم هنا بعد المقابلة وفحص المستندات، مش الكابتنة نفسها."'),
 ('children:["Last ",M.window_days??30," days"]', 'children:["آخر ",M.window_days??30," يوم"]'),
 ('title:"Women and children"', 'title:"النساء والأطفال"'),
]
for a, b in PB:
    n = SB.count(a); SB = SB.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:45])
open(DST, 'w', encoding='utf-8').write(SB)

# --- settings: the 'default' line shows the Arabic label of the default value, not the raw one ---
SC = open(DST, encoding='utf-8').read()
PB2 = [('children:["الافتراضي: ",String(F.default)]',
        'children:["الافتراضي: ",F.type==="bool"?(String(F.default)==="true"?"مفعّل":"متوقف"):(((F.options||[]).find(o=>String(o.value)===String(F.default))||{}).label_ar??String(F.default))]')]
for a, b in PB2:
    n = SC.count(a); SC = SC.replace(a, b)
    print(('OK  ' if n else 'MISS'), n, a[:45])
open(DST, 'w', encoding='utf-8').write(SC)

# --- cancellation reason: show the Arabic label the API sends ---
SD = open(DST, encoding='utf-8').read()
n1 = SD.count('children:X.reason}')
SD = SD.replace('children:X.reason}', 'children:X.reason_ar??X.reason}')
print('reason cells patched', n1)

# --- women and children: draw the page immediately instead of waiting for three requests ---
old_wait = 'if(u.isLoading||h.isLoading||o.isLoading)return i.jsx(gn,{});'
n2 = SD.count(old_wait)
SD = SD.replace(old_wait, '')
print('loading gate removed', n2)

# --- the approved-captains list asks for 50 drivers; 20 is what the card shows ---
old_page = 'bs("/admin/drivers",{women_mode:"approved",per_page:50})'
n3 = SD.count(old_page)
SD = SD.replace(old_page, 'bs("/admin/drivers",{women_mode:"approved",per_page:20})')
print('per_page 20', n3)
open(DST, 'w', encoding='utf-8').write(SD)

# --- third batch: template strings and server-sent unit words ---
S2 = open(DST, encoding='utf-8').read()
Q = [
 ('Analytics and reports — ', 'تحليلات وتقارير — '),
 ('children:F.description_ar||F.description',
  'children:(F.description_ar||F.description).replace("(days)","(أيام)").replace("(EGP)","(ج.م)")'),
]
for a, b in Q:
    n = S2.count(a)
    print(('OK  ' if n else 'MISS'), n, a[:60])
    S2 = S2.replace(a, b)
open(DST, 'w', encoding='utf-8').write(S2)
print('bytes', len(S2.encode()))


# --- fourth batch: safety/women/calls/hex/rewards paragraphs, enum chips, report period ---
S4 = open(DST, encoding="utf-8").read()
R2 = [
 ('"A captain sends a selfie and waits for your approval before taking trips. Off means any approved captain can go online as before."',
  '"الكابتن بيبعت سيلفي ويستنى موافقتك قبل ما ياخد رحلات. لو مقفول، أي كابتن معتمد يقدر ينزل أونلاين زي الأول."'),
 ('"Rider and captain call each other inside the app over the internet. No phone numbers are shown and no telephony bill. Off means the call button is unavailable."',
  '"الراكب والكابتن بيكلموا بعض جوه التطبيق عن طريق الإنترنت. مفيش أرقام تليفونات بتظهر ومفيش فاتورة خط أرضي. لو مقفول، زرار المكالمة مش متاح."'),
 ('"A captain who has not moved for 10 minutes on an active ride is asked if he is still with the rider. Any real movement resets that. No answer within 2 minutes and the ride lands here, and the rider (or the guardian on a child ride) is told."',
  '"الكابتن اللي مبيتحركش 10 دقايق في رحلة شغالة بيتسأل إذا كان لسه مع الراكب. أي حركة حقيقية بتصفّر العداد. لو مردش في خلال دقيقتين، الرحلة بتوصل هنا، وبيتبلّغ الراكب (أو الولي في رحلة طفل)."'),
 ('"Every call is logged here with the ride, who started it and how long it stayed open. Audio goes straight between the two phones, never through our server, and the log holds no phone numbers."',
  '"كل مكالمة بتتسجل هنا مع الرحلة ومين بدأها ومدة ما كانت مفتوحة. الصوت بيمشي مباشرة بين التليفونين، وعمره ما بيعدي على السيرفر، والسجل مفيهوش أرقام تليفونات."'),
 ('" today, "', '" النهاردة، "'),
 ('" total)"]', '" إجمالي)"]'),
 ('"Example: 8 trips and 40 ج.م على الفترة اليومية means any captain who finishes 8 trips today بياخد 40 ج.م، مرة واحدة. The count resets "',
  '"مثال: 8 رحلات و40 ج.م على الفترة اليومية يعني أي كابتن يخلص 8 رحلات النهاردة بياخد 40 ج.م، مرة واحدة. العداد بيترجع "'),
 ('", and every payment is logged below with the captain\'s name."',
  '"، وكل دفعة بتتسجل تحت باسم الكابتن."'),
 ('?"every day at midnight":"every Saturday"', '?"كل يوم الساعة 12 بالليل":"كل سبت"'),
 ('re.period==="daily"?"Every day":"Every week"', 're.period==="daily"?"كل يوم":"كل أسبوع"'),
 ('children:u?"Hide":', 'children:u?"إخفاء":'),
 ('"Grey shows demand/supply. Yellow, orange and red are surge. Hex edge "',
  '"الرمادي بيوضح الطلب والعرض. الأصفر والبرتقالي والأحمر زيادة سعرية. حدود السداسي "'),
 ('" km. Surge cap x"', '" كم. أقصى مضاعف x"'),
 ('". Computed surge is "', '". الزيادة المحسوبة "'),
 (',T.surge_enabled?"on":"off",', ',T.surge_enabled?"مفعّلة":"مقفولة",'),
 ('" (needs "', '" (محتاجة "'),
 ('"+ open requests in a hex)."', '"+ طلبات مفتوحة في السداسي)."'),
 ('`Hex ${t.cell}`', '`سداسي ${t.cell}`'),
]
import re as _re
S4 = _re.sub(r'"Separate from women.*?male captain\."',
 '"منفصل عن وضع النساء. لو مقفول، التطبيقات بتخفي الاختيار والسيرفر بيرفض الحجز. لو مفتوح، الولي يقدر يحجز، والرحلة بتتسند لكابتن أنثى دايمًا: مفيش رجوع لكابتن ذكر."', S4, count=1)
for a, b in R2:
    S4 = S4.replace(a, b)
S4 = S4.replace('["disputed","rider_paid","confirmed","all"].map(O=>i.jsx(nt,{size:"sm",variant:O===t?"default":"outline",onClick:()=>r(O),children:O},O))',
 '["disputed","rider_paid","confirmed","all"].map(O=>i.jsx(nt,{size:"sm",variant:O===t?"default":"outline",onClick:()=>r(O),children:{"disputed":"متنازع عليه","rider_paid":"الراكب دفع","confirmed":"مؤكد","all":"الكل"}[O]},O))')
S4 = S4.replace('description:`تحليلات وتقارير — ${O}`', 'description:`تحليلات وتقارير — ${({weekly:"أسبوعي",daily:"يومي",monthly:"شهري",custom:"مخصص"})[e]||O}`')
open(DST, "w", encoding="utf-8").write(S4)
print("fixes4 bytes", len(S4.encode()))

# --- fifth batch: Arabic dates everywhere and the last status chips ---
import re as _re2
S5 = open(DST, encoding='utf-8').read()
S5, n_date = _re2.subn(r'new Date\(([A-Za-z0-9_.$]+)\)\.toLocaleString\(\)',
                      r'new Date(\1).toLocaleString("ar-EG",{dateStyle:"short",timeStyle:"short"})', S5)
S5 = S5.replace('jEe={ride:', 'jEe={ride:')
open(DST, 'w', encoding='utf-8').write(S5)
print('dates localized:', n_date, 'bytes', len(S5.encode()))

# --- sixth batch: the capitalize() helper that turns raw statuses into chip text ---
S6 = open(DST, encoding='utf-8').read()
_old = 'const KM=e=>(e??"-").replace(/_/g," ").replace(/^\\w/,t=>t.toUpperCase())'
_new = ('const KM=e=>({approved:"معتمد",pending_review:"مستني المراجعة",rejected:"مرفوض",'
        'pending:"مستني",completed:"مكتملة",failed:"فشل",refunded:"مسترد",cancelled:"ملغي",'
        'suspended:"موقوف",active:"شغال",open:"مفتوحة",closed:"مقفولة",resolved:"اتحلت",'
        'in_progress:"جارية",paid:"مدفوع",unpaid:"غير مدفوع",disputed:"متنازع عليه",'
        'confirmed:"مؤكد",rider_paid:"الراكب دفع"}[e]??(e??"-").replace(/_/g," ").replace(/^\\w/,t=>t.toUpperCase()))')
print('KM replaced:', S6.count(_old))
S6 = S6.replace(_old, _new)
open(DST, 'w', encoding='utf-8').write(S6)
print('bytes', len(S6.encode()))

# --- seventh batch: payment method shown raw (cash / wallet / instapay) ---
S7 = open(DST, encoding='utf-8').read()
_pm_old = '{header:"طريقة الدفع",accessor:W=>W.paymentMethod??"—"}'
_pm_new = ('{header:"طريقة الدفع",accessor:W=>W.paymentMethod??"—",cell:W=>i.jsx("span",{children:'
           '({cash:"كاش",wallet:"محفظة",instapay:"إنستاباي",card:"كارت"})[W.paymentMethod]??W.paymentMethod??"—"})}')
print('payment method column:', S7.count(_pm_old))
S7 = S7.replace(_pm_old, _pm_new)
open(DST, 'w', encoding='utf-8').write(S7)
print('bytes', len(S7.encode()))

# --- eighth batch: the $ icon in the KPI cards becomes a wallet ---
S8 = open(DST, encoding='utf-8').read()
_wallet = ('const PlWallet=nr("Wallet",[["path",{d:"M19 7V4a1 1 0 0 0-1-1H5a2 2 0 0 0 0 4h15a1 1 0 0 1 1 1v4h-3a2 2 0 0 0 0 4h3a1 1 0 0 0 1-1v-2a1 1 0 0 0-1-1",key:"w1"}],'
           '["path",{d:"M3 5v14a2 2 0 0 0 2 2h15a1 1 0 0 0 1-1v-4",key:"w2"}]]);')
_anchor = 'const Pl=nr("DollarSign"'
print('anchor found:', S8.count(_anchor))
S8 = S8.replace(_anchor, _wallet + _anchor, 1)
_pairs = [
 ('i.jsx(Pl,{className:"h-5 w-5 text-emerald-500"})', 'i.jsx(PlWallet,{className:"h-5 w-5 text-emerald-500"})'),
 ('icon:Pl,variant:"green"', 'icon:PlWallet,variant:"green"'),
 ('icon:Pl,variant:"blue"', 'icon:PlWallet,variant:"blue"'),
 ('i.jsx(Pl,{className:"h-5 w-5"}),"Financial Sum', 'i.jsx(PlWallet,{className:"h-5 w-5"}),"Financial Sum'),
 ('i.jsx(Pl,{className:"h-4 w-4 text-amber-600"})', 'i.jsx(PlWallet,{className:"h-4 w-4 text-amber-600"})'),
]
for a, b in _pairs:
    print(' ', S8.count(a), a[:50])
    S8 = S8.replace(a, b)
open(DST, 'w', encoding='utf-8').write(S8)
print('bytes', len(S8.encode()))
