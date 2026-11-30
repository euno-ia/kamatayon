<?php
declare(strict_types=1);

/* Port of services/llm.py, services/public_assistant.py and services/rag.py */

require_once __DIR__ . '/rag.php';

/* ================= LLM provider ================= */
function llm_provider(): ?string {
    $p = lc(trim(env('AI_PROVIDER')));
    $have = ['groq' => env('GROQ_API_KEY') !== '', 'xai' => env('XAI_API_KEY') !== '', 'openai' => env('OPENAI_API_KEY') !== '', 'gemini' => env('GEMINI_API_KEY') !== ''];
    if ($p !== '') return !empty($have[$p]) ? $p : null;
    foreach (['groq', 'xai', 'openai', 'gemini'] as $k) if ($have[$k]) return $k;
    return null;
}
function llm_complete(string $system, array $messages): string {
    $pv = llm_provider();
    try {
        if ($pv === 'groq') {
            $body = ['model' => env('GROQ_MODEL', 'llama-3.3-70b-versatile'), 'messages' => array_merge([['role' => 'system', 'content' => $system]], $messages), 'max_completion_tokens' => 80, 'temperature' => 0];
            $r = http_post_json('https://api.groq.com/openai/v1/chat/completions', ['Authorization: Bearer ' . env('GROQ_API_KEY')], $body);
            return trim((string)($r['choices'][0]['message']['content'] ?? ''));
        }
        if ($pv === 'xai') {
            $body = ['model' => env('XAI_MODEL', 'grok-4-1-fast-non-reasoning'), 'messages' => array_merge([['role' => 'system', 'content' => $system]], $messages), 'max_tokens' => 900, 'temperature' => 0];
            $r = http_post_json('https://api.x.ai/v1/chat/completions', ['Authorization: Bearer ' . env('XAI_API_KEY')], $body);
            return trim((string)$r['choices'][0]['message']['content']);
        }
        if ($pv === 'openai') {
            $model = env('OPENAI_MODEL', 'gpt-4o-mini');
            $body = ['model' => $model, 'max_completion_tokens' => 900, 'messages' => array_merge([['role' => 'system', 'content' => $system]], $messages)];
            if (str_starts_with($model, 'gpt-4')) $body['temperature'] = 0;
            $r = http_post_json('https://api.openai.com/v1/chat/completions', ['Authorization: Bearer ' . env('OPENAI_API_KEY')], $body);
            return trim((string)$r['choices'][0]['message']['content']);
        }
        if ($pv === 'gemini') {
            $model = env('GEMINI_MODEL', 'gemini-flash-latest');
            $body = ['systemInstruction' => ['parts' => [['text' => $system]]],
                'contents' => array_map(fn($m) => ['role' => $m['role'] === 'user' ? 'user' : 'model', 'parts' => [['text' => $m['content']]]], $messages),
                'generationConfig' => ['temperature' => 0, 'maxOutputTokens' => 1200]];
            $r = http_post_json("https://generativelanguage.googleapis.com/v1beta/models/$model:generateContent", ['x-goog-api-key: ' . env('GEMINI_API_KEY')], $body);
            return trim(implode('', array_map(fn($p) => $p['text'] ?? '', $r['candidates'][0]['content']['parts'])));
        }
    } catch (TypeError | ErrorException $e) { error_log('[AI ERROR] unexpected response shape'); throw new RuntimeException('ai'); }
    throw new RuntimeException('ai');
}

/* ================= helpers ================= */
function tr3(string $lang, string $en, string $tl, string $ceb): string { return ['en' => $en, 'tl' => $tl, 'ceb' => $ceb][$lang] ?? $en; }
function lang_ok(string $l): string { return isset(LANGS[$l]) ? $l : 'en'; }
function rx(string $p, string $s): bool { return (bool)preg_match($p . 'u', $s); }
function words(string $s, string $cls = 'a-zñ'): array { preg_match_all('/[' . $cls . ']+/u', $s, $m); return $m[0]; }

/* ================= patient RAG ================= */
const DAYNAMES = ['monday' => 0, 'lunes' => 0, 'tuesday' => 1, 'martes' => 1, 'wednesday' => 2, 'miyerkules' => 2, 'miyerkoles' => 2, 'thursday' => 3, 'huwebes' => 3, 'friday' => 4, 'biyernes' => 4, 'saturday' => 5, 'sabado' => 5];
const SPEC = ['dentist' => 'dentistry', 'dental' => 'dentistry', 'pediatrician' => 'pediatrics', 'pedia' => 'pediatrics', 'ob' => 'obstetrics', 'gyne' => 'gynecology', 'derma' => 'dermatology', 'skin' => 'dermatology', 'geriatric' => 'geriatrics', 'elderly' => 'geriatrics', 'obgyne' => 'obstetrics', 'obgyn' => 'obstetrics', 'obgy' => 'obstetrics', 'obstetrician' => 'obstetrics', 'gynecologist' => 'gynecology', 'pediatric' => 'pediatrics', 'dentists' => 'dentistry'];
const STOP = ['the','a','an','of','is','are','in','at','to','for','and','or','ang','ng','sa','mga','ba','ni','si','nga','what','who','where','when','how','do','does','can','i','my','me','you','your','am','it','this','that','there','any'];
const DUTYW = ['duty','available','availability','doctor','doctors','doktor','duktor','schedule','schedules','iskedyul','naka','nakaduty'];
const FILLER = ['please','pls','kindly','naman','right','currently','anyone','anybody','someone','ngayon','karon','tomorrow','today','bukas','ugma','week','there','their','which','would','could','might','maybe','about','around','still','ang','ba','po','nga','unsa','sino','sinong','kinsa','may','meron'];
const KEYS = ['yakap','philhealth','checkup','checkups','record','records','history','duty','available','doctor','doctors','schedule','schedules','today','tomorrow','barangay','barangays','facility','facilities','registered','register','doktor','duktor','iskedyul','kalendaryo','karon','ngayon','bukas','ugma','monday','lunes','tuesday','martes','wednesday','miyerkules','miyerkoles','thursday','huwebes','friday','biyernes','saturday','sabado'];

function refuse(string $lang): string {
    return ['en' => "I don't have that information in the DOCheck! system. Please contact RHU Cantilan directly.",
        'tl' => 'Wala akong impormasyong iyan sa DOCheck! system. Makipag-ugnayan po sa RHU Cantilan.',
        'ceb' => 'Wala koy kasayuran niana sa DOCheck! system. Palihug kontaka ang RHU Cantilan.'][$lang] ?? '';
}
function basic_answer(string $question, string $lang): ?string {
    $text = lc(trim($question));
    $time = preg_match('/\b([01]?\d|2[0-3]):([0-5]\d)\b/u', $text, $tm);
    $asks = rx('/\b(what|mean|means|meaning|that|ibig|ipaliwanag|unsa|pasabot|kahulugan)\b/', $text);
    if ($time && $asks) {
        $h = (int)$tm[1]; $disp = (($h % 12) ?: 12) . ':' . $tm[2] . ' ' . ($h < 12 ? 'AM' : 'PM');
        return tr3($lang, "{$tm[0]} is $disp in 12-hour time.", "Ang {$tm[0]} ay katumbas ng $disp sa 12-hour na format.", "Ang {$tm[0]} kay katumbas sa $disp sa 12-hour nga pormat.");
    }
    if (preg_match('/^(hi|hello|hey|good morning|good afternoon|good evening|kumusta|kamusta|maayong buntag|maayong hapon|maayong gabii)[!. ]*$/u', $text))
        return tr3($lang, 'Hello! I can help with doctor schedules, YAKAP status, your check-up records, and RHU information.',
            'Kumusta! Makakatulong ako sa iskedyul ng mga doktor, status ng YAKAP, iyong mga check-up, at impormasyon tungkol sa RHU.',
            'Kumusta! Makatabang ko sa iskedyul sa mga doktor, kahimtang sa YAKAP, imong mga check-up, ug impormasyon bahin sa RHU.');
    return null;
}
function weekday0(string $d): int { return (int)(new DateTimeImmutable($d))->format('N') - 1; }
function day_label(string $d, string $lang = 'en'): string {
    $x = new DateTimeImmutable($d); $t = new DateTimeImmutable('today'); $i = weekday0($d);
    $day = $x->format('l');
    if ($lang === 'tl') $day = ['Lunes', 'Martes', 'Miyerkules', 'Huwebes', 'Biyernes', 'Sabado', 'Linggo'][$i];
    elseif ($lang === 'ceb') $day = ['Lunes', 'Martes', 'Miyerkules', 'Huwebes', 'Biyernes', 'Sabado', 'Domingo'][$i];
    $suffix = $x == $t ? tr3($lang, ' (today)', ' (ngayon)', ' (karon)') : ($x == $t->modify('+1 day') ? tr3($lang, ' (tomorrow)', ' (bukas)', ' (ugma)') : '');
    return "$day $d$suffix";
}
function status_label(string $s, string $lang): string {
    $m = ['tl' => ['On Duty' => 'Naka-duty', 'Off Duty' => 'Walang duty', 'On Leave' => 'Naka-leave', 'Fully Booked' => 'Puno na'],
          'ceb' => ['On Duty' => 'Naka-duty', 'Off Duty' => 'Walay duty', 'On Leave' => 'Naka-leave', 'Fully Booked' => 'Puno na']];
    return $m[$lang][$s] ?? $s;
}
function chat_load(): array {
    $days = work_days(6);
    $docs = q('select id,name,specialty from doctors order by name');
    $sch = [];
    foreach (q('select doctor_id,date,status,shift from schedules where date in (' . marks(6) . ')', $days) as $r) $sch[$r['doctor_id'] . '|' . $r['date']] = [$r['status'], $r['shift']];
    return [$days, $docs, $sch];
}
function st_of(array $sch, $id, string $d): array { return $sch["$id|$d"] ?? ['Off Duty', '']; }
function own_data(int $uid): array {
    return [q('select name,barangay,patient_no from users where id=?', [$uid], true),
        q('select r.name,y.date from yakap y join rhu_units r on r.id=y.rhu_id where patient_id=?', [$uid], true),
        pii_rows(q('select date,doctor,notes,followup from checkups where patient_id=? order by date desc limit 5', [$uid]))];
}
function chat_schedule_ctx(): string {
    [$days, $docs, $sch] = chat_load();
    $t = new DateTimeImmutable('today'); $tm = $t->modify('+1 day');
    $L = ['TODAY: ' . $t->format('l Y-m-d') . ($t->format('N') === '7' ? ' (Sunday: RHU Cantilan has no schedule today)' : '') . '.',
          'TOMORROW: ' . $tm->format('l Y-m-d') . ($tm->format('N') === '7' ? ' (Sunday: no schedule)' : '') . '. The schedule covers only these 6 days (Monday-Saturday, no Sunday).',
          'DOCTOR SCHEDULE AT RHU CANTILAN:'];
    foreach ($days as $d) {
        $on = []; $off = [];
        foreach ($docs as $x) {
            [$s, $sh] = st_of($sch, $x['id'], $d);
            if ($s === 'On Duty') $on[] = "{$x['name']} ({$x['specialty']}) $sh"; else $off[] = "{$x['name']} ({$x['specialty']}) - $s";
        }
        $L[] = day_label($d) . "\n  ON DUTY: " . ($on ? implode('; ', $on) : 'none') . "\n  NOT ON DUTY: " . ($off ? implode('; ', $off) : 'none');
    }
    $L[] = 'DOCTORS: ' . implode('; ', array_map(fn($x) => "{$x['name']} - {$x['specialty']}", $docs));
    return implode("\n", $L);
}
function grounded(string $text, array $names): bool {
    if (!preg_match_all("/Dr\\.?\\s+([A-Z][\\w'\\-]+(?:\\s+[A-Z][\\w'\\-]+)*)/u", $text, $ms)) return true;
    foreach ($ms[1] as $full) {
        $toks = array_slice(preg_split('/\s+/', $full), 0, 2);
        $ok = false;
        foreach ($names as $n) {
            $all = true;
            foreach ($toks as $t) if (!str_contains(lc($n), lc($t))) { $all = false; break; }
            if ($all) { $ok = true; break; }
        }
        if (!$ok) return false;
    }
    return true;
}
function kb_lookup(string $question): ?string {
    $qt = array_filter(words(lc($question)), fn($w) => !in_array($w, STOP, true) && mb_strlen($w) > 2);
    $qt = array_unique($qt); $best = null; $bs = 0;
    foreach (q('select title,body from kb') as $r) {
        $s = count(array_intersect($qt, array_unique(words(lc($r['title'] . ' ' . $r['body'])))));
        if ($s > $bs) { $best = $r; $bs = $s; }
    }
    return ($best && $bs >= min(2, max(count($qt), 1))) ? $best['body'] : null;
}
function close_match(string $w, array $vocab, float $cut = 0.8): string {
    $best = null; $bs = -1.0;
    foreach ($vocab as $v) {
        if ($v === '') continue;
        similar_text($w, $v, $pct); $s = $pct / 100;
        if ($s >= $cut && ($s > $bs || ($s == $bs && $v > $best))) { $best = $v; $bs = $s; }
    }
    return $best ?? $w;
}

function chat_rules(string $question, int $uid, string $lang): string {
    $lang = lang_ok($lang);
    [$days, $docs, $sch] = chat_load();
    $vocab = array_values(array_unique(array_merge(KEYS, array_keys(SPEC),
        array_merge(...array_map(fn($d) => array_map(fn($p) => trim(lc($p), '.'), preg_split('/\s+/', trim($d['name']))), $docs ?: [['name' => '']])),
        array_map(fn($d) => lc($d['specialty']), $docs))));
    $vset = array_flip($vocab);
    $fix = fn($x) => (isset($vset[$x]) || mb_strlen($x) < 4) ? $x : close_match($x, $vocab);
    $ql = implode(' ', array_map($fix, words(lc($question), 'a-zñ\-')));
    $w = array_flip(words($ql)); $t = new DateTimeImmutable('today');
    $has = fn(array $set) => (bool)array_intersect_key($w, array_flip($set));
    $want = [];
    if ($has(['today', 'ngayon', 'karon'])) $want[] = $t->format('Y-m-d');
    if ($has(['tomorrow', 'bukas', 'ugma'])) $want[] = $t->modify('+1 day')->format('Y-m-d');
    foreach (DAYNAMES as $k => $i) if (isset($w[$k])) { foreach ($days as $d) if (weekday0($d) === $i) { $want[] = $d; break; } }
    if ($has(['sunday', 'linggo', 'domingo']))
        return tr3($lang, 'RHU Cantilan has no doctor schedule on Sunday.', 'Walang iskedyul ng doktor ang RHU Cantilan tuwing Linggo.', 'Walay iskedyul sa doktor ang RHU Cantilan kada Domingo.');
    if (!$want && $has(['week', 'schedule', 'schedules', 'iskedyul', 'kalendaryo'])) $want = $days;
    $want = array_values(array_unique($want)); $out = [];
    [$u, $y, $ck] = own_data($uid);
    if (rx('/\b(other patients?|another patient|all patients|patient list|everyone|somebody else|other people|ibang pasyente|ubang pasyente)\b/', $ql))
        return tr3($lang, 'I can only share your own records. Please contact RHU Cantilan staff for other patient information.',
            'Ang sarili mong mga rekord lamang ang maibabahagi ko. Makipag-ugnayan sa kawani ng RHU Cantilan para sa impormasyon ng ibang pasyente.',
            'Ang imong kaugalingong mga rekord ra ang akong ma-share. Kontaka ang staff sa RHU Cantilan para sa impormasyon sa laing pasyente.');
    if ($has(['yakap', 'philhealth'])) {
        $definition = rx('/\b(what|unsa|ano|kahulugan|ibig)\b/', $ql) && !$has(['status', 'registered', 'register', 'my', 'ako', 'akong']);
        if ($definition) {
            $out[] = tr3($lang, 'YAKAP is the PhilHealth primary care program. Patients register with one participating health center.',
                'Ang YAKAP ay programa ng PhilHealth para sa pangunahing pangangalagang pangkalusugan. Nagpaparehistro ang pasyente sa isang kasaling health center.',
                'Ang YAKAP mao ang programa sa PhilHealth para sa pangunang pag-atiman sa panglawas. Magparehistro ang pasyente sa usa ka health center nga apil sa programa.');
        } else {
            $status = $y
                ? tr3($lang, "You are registered for YAKAP at **{$y['name']}** (since {$y['date']}).", "Nakarehistro ka sa YAKAP sa **{$y['name']}** mula noong {$y['date']}.", "Narehistro ka sa YAKAP sa **{$y['name']}** sukad {$y['date']}.")
                : tr3($lang, 'You are **not registered** in YAKAP at any facility yet. Please visit RHU Cantilan staff to register.',
                    'Hindi ka pa **rehistrado** sa YAKAP sa anumang pasilidad. Makipag-ugnayan sa kawani ng RHU Cantilan para magparehistro.',
                    'Wala ka pa **marehistro** sa YAKAP sa bisan unsang pasilidad. Kontaka ang staff sa RHU Cantilan aron magparehistro.');
            if (rx('/facilit|where|saan|asa|diin/', $ql)) {
                $f = implode(', ', array_column(q('select name from rhu_units order by id'), 'name'));
                $status .= tr3($lang, "\n- YAKAP facilities: $f", "\n- Mga pasilidad ng YAKAP: $f", "\n- Mga pasilidad sa YAKAP: $f");
            }
            $out[] = $status;
        }
    }
    if ($has(['checkup', 'checkups', 'record', 'records', 'history', 'konsulta', 'consultation', 'visit', 'visits']) || rx('/check[- ]?ups?/', $ql)) {
        $fmt = fn($c) => "- **{$c['date']}** with {$c['doctor']}: " . ($c['notes'] ?: 'no notes') . ($c['followup'] ? " (follow-up {$c['followup']})" : '');
        $out[] = $ck
            ? tr3($lang, "Your recent check-ups:\n", "Mga kamakailang check-up mo:\n", "Bag-o lang nimong mga check-up:\n") . implode("\n", array_map($fmt, $ck))
            : tr3($lang, 'You have no check-up records on file yet.', 'Wala pang nakatalang check-up para sa iyo.', 'Wala pay naka-file nga mga check-up para nimo.');
    }
    $dm = function ($d) use ($w, $ql) {
        $parts = array_values(array_filter(array_map(fn($p) => trim(lc($p), '.'), preg_split('/\s+/', trim($d['name']))), fn($p) => $p !== 'dr' && $p !== ''));
        $sp = lc($d['specialty']);
        if ($parts && (isset($w[end($parts)]) || isset($w[$parts[0]]))) return true;
        if ($sp !== '' && str_contains($ql, $sp)) return true;
        foreach (SPEC as $k => $v) if (isset($w[$k]) && str_contains($sp, $v)) return true;
        return false;
    };
    $hit = array_values(array_filter($docs, $dm));
    $duty_q = $has(DUTYW) || (bool)$want;
    $names = [];
    foreach ($docs as $d) { foreach (preg_split('/\s+/', trim($d['name'])) as $p) $names[trim(lc($p), '.')] = 1; foreach (words(lc($d['specialty'])) as $x) $names[$x] = 1; }
    $known = array_flip(array_merge(KEYS, array_keys(SPEC), STOP, FILLER, DUTYW, array_keys($names)));
    $leftover = array_filter(array_keys($w), fn($x) => mb_strlen((string)$x) >= 5 && !isset($known[$x]));

    if ($hit && count($hit) < count($docs)) {
        $dates = $want ?: [$days[0]];
        foreach (array_slice($hit, 0, 4) as $d) {
            $rows = [];
            foreach ($dates as $x) if (in_array($x, $days, true)) { [$s, $sh] = st_of($sch, $d['id'], $x); $rows[] = [$x, $s, $sh]; }
            if (!$rows) {
                $out[] = tr3($lang, "**{$d['name']}** ({$d['specialty']}) has no schedule for that date (Sunday or outside the 6-day schedule).",
                    "Walang iskedyul si **{$d['name']}** ({$d['specialty']}) sa petsang iyon (Linggo o lampas sa anim na araw na iskedyul).",
                    "Walay iskedyul si **{$d['name']}** ({$d['specialty']}) nianang petsaha (Domingo o lapas sa 6 ka adlaw nga iskedyul).");
                continue;
            }
            if (count($rows) === 1) {
                [$x, $s_, $sh] = $rows[0]; $sl = status_label($s_, $lang); $dl = day_label($x, $lang);
                $line = tr3($lang, "**{$d['name']}** ({$d['specialty']}) is **$sl** on $dl", "Si **{$d['name']}** ({$d['specialty']}) ay **$sl** sa $dl", "Si **{$d['name']}** ({$d['specialty']}) kay **$sl** sa $dl");
                $line .= $s_ === 'On Duty' ? ", $sh." : '.';
                if ($s_ !== 'On Duty') {
                    $nxt = null;
                    foreach ($days as $yy) if ($yy > $x && st_of($sch, $d['id'], $yy)[0] === 'On Duty') { $nxt = $yy; break; }
                    if ($nxt) { $nl = day_label($nxt, $lang); $ns = st_of($sch, $d['id'], $nxt)[1];
                        $line .= tr3($lang, " Next on duty: **$nl**, $ns.", " Susunod na duty: **$nl**, $ns.", " Sunod nga duty: **$nl**, $ns."); }
                    else $line .= tr3($lang, ' No upcoming on-duty day in the 6-day schedule.', ' Walang susunod na araw ng duty sa anim na araw na iskedyul.', ' Walay sunod nga adlaw nga duty sulod sa 6 ka adlaw nga iskedyul.');
                }
                if (rx('/\b(is there|are there|any|may|naa bay|meron bang|mayroon bang|naka|ba)\b/', $ql) && $duty_q)
                    $line = ($s_ === 'On Duty' ? tr3($lang, 'Yes. ', 'Oo. ', 'Oo. ') : tr3($lang, 'No. ', 'Wala. ', 'Wala. ')) . $line;
                $out[] = $line;
            } else {
                $out[] = "**{$d['name']}** ({$d['specialty']})\n" . implode("\n", array_map(fn($r) => '- ' . day_label($r[0], $lang) . ': ' . status_label($r[1], $lang) . ($r[1] === 'On Duty' ? " {$r[2]}" : ''), $rows));
            }
        }
    } elseif ($duty_q && $leftover && !$out) {
        $specs = array_unique(array_column($docs, 'specialty')); sort($specs);
        $out[] = tr3($lang, "I couldn't find a doctor or specialty matching that at RHU Cantilan. These are the specialties available:\n",
            "Wala akong mahanap na doktor o espesyalisasyon na tumutugma sa RHU Cantilan. Narito ang mga available na espesyalisasyon:\n",
            "Wala koy nakit-an nga doktor o espesyalidad nga motakdo sa RHU Cantilan. Mao kini ang mga espesyalidad nga anaa:\n") . implode("\n", array_map(fn($s) => "- $s", $specs));
    } elseif ($duty_q) {
        foreach ($want ?: [$days[0]] as $x) {
            if (!in_array($x, $days, true)) {
                $out[] = tr3($lang, "**" . day_label($x, $lang) . "**\n- RHU Cantilan has no doctor schedule for this date (Sunday or outside the 6-day schedule).",
                    "**" . day_label($x, $lang) . "**\n- Walang iskedyul ng doktor ang RHU Cantilan sa petsang ito (Linggo o lampas sa anim na araw na iskedyul).",
                    "**" . day_label($x, $lang) . "**\n- Walay iskedyul sa doktor ang RHU Cantilan niining petsaha (Domingo o lapas sa 6 ka adlaw nga iskedyul).");
                continue;
            }
            $on = array_values(array_filter($docs, fn($d) => st_of($sch, $d['id'], $x)[0] === 'On Duty'));
            $out[] = '**' . day_label($x, $lang) . "**\n" . ($on
                ? implode("\n", array_map(fn($d) => "- **{$d['name']}** - {$d['specialty']} | " . st_of($sch, $d['id'], $x)[1], $on))
                : '- ' . tr3($lang, 'No doctors are on duty.', 'Walang doktor na naka-duty.', 'Walay doktor nga naka-duty.'));
        }
    }
    if ($has(['barangay', 'barangays', 'brgy', 'sakop', 'saklaw', 'covered', 'coverage']))
        $out[] = tr3($lang, 'RHU Cantilan covers these barangays: ', 'Sakop ng RHU Cantilan ang mga barangay na ito: ', 'Kini nga mga barangay sakop sa RHU Cantilan: ') . implode(', ', BARANGAYS) . '.';
    if (!$out) { $kb = kb_lookup($question); if ($kb) $out[] = $kb; }
    if (!$out && $has(['patients', 'everyone', 'others', 'lahat']))
        return tr3($lang, 'I can only share your own records. For information about other patients, please contact RHU Cantilan staff.',
            'Ang sarili mong mga rekord lamang ang maibabahagi ko. Para sa impormasyon ng ibang pasyente, makipag-ugnayan sa kawani ng RHU Cantilan.',
            'Ang imong kaugalingong mga rekord ra ang akong ma-share. Para sa impormasyon sa laing pasyente, kontaka ang staff sa RHU Cantilan.');
    return $out ? implode("\n\n", $out) : refuse($lang);
}
