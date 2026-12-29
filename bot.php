<?php
// ERP bot: "hi" = attendance, "result" = results, plus change alerts every 5 minutes.
// Run by cron every minute. Needs config.php beside it.
require __DIR__ . '/config.php';

const BOT_DIR = __DIR__ . '/../tmp';
function botPages() {
    if (!defined('PAGES') || !is_array(PAGES)) throw new Exception('PAGES must be defined as an array in config.php.');
    return [
        'Attendance' => PAGES['Attendance'] ?? null,
        'Results' => PAGES['Results'] ?? null,
    ];
}
const MIN_PERCENT = 75;
const S = 2; // image sharpness
const CACHE_SECONDS = 330; // the 5-minute monitor refreshes the cache
const TODAY_CACHE_SECONDS = 90; // fast fresh window for `today` command
const STALE_CACHE_SECONDS = 21600; // serve cached data instantly up to 6h while refreshing silently
const ACCESS_RETRY_COOLDOWN_DEFAULT = 86400; // 24 hours retry cooldown after rejection
const ADMIN_BRIEFING_IDLE_DEFAULT = 1800; // 30 minutes idle gap triggers admin-online briefing
const ACCESS_RESOLVED_MAX = 200; // keep newest resolved requests while baselines stay forever

$DEFERRED_REFRESH_QUEUE = []; // [hash => ['cookie' => ..., 'dir' => ..., 'urls' => [...]]]

function http($url, array $opt = [], &$meta = null) {
    // Per-host handle pool keeps separate warm TCP+TLS sockets for Telegram and the ERP server.
    static $handles = [];
    $hostKey = strtolower((string)(parse_url($url, PHP_URL_HOST) ?: 'default'));
    if (!isset($handles[$hostKey])) {
        $handles[$hostKey] = curl_init();
    } else {
        curl_reset($handles[$hostKey]);
    }
    $ch = $handles[$hostKey];
    $set = [];
    $deleted = [];
    $location = '';
    $opt[CURLOPT_HEADERFUNCTION] = function ($c, $line) use (&$set, &$deleted, &$location) {
        if (stripos($line, 'HTTP/') === 0) {
            $location = '';
        } elseif (preg_match('/^Location:\s*(.+)$/i', $line, $m)) {
            $location = trim($m[1]);
        } elseif (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;\r\n]*)(.*)$/i', $line, $m)) {
            $name = $m[1];
            $val = $m[2];
            $attrs = $m[3];
            if ($val === '' || preg_match('/;\s*max-age\s*=\s*0(\D|$)/i', $attrs)) {
                unset($set[$name]);
                $deleted[$name] = true;
            } else {
                $set[$name] = $val;
                unset($deleted[$name]);
            }
        }
        return strlen($line);
    };
    $defaults = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_ENCODING => '',
        CURLOPT_TCP_NODELAY => true,
        CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
    ];
    if (defined('CURLOPT_TCP_KEEPALIVE')) {
        $defaults[CURLOPT_TCP_KEEPALIVE] = 1;
    }
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt_array($ch, $opt + $defaults);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $final = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
    if ($meta !== null) $meta = ['code' => $code, 'location' => $location, 'deleted' => $deleted];
    if ($body === false || $code >= 400) throw new Exception("Request failed (HTTP $code)");
    return [$body, $final, $set];
}

function tg($method, array $data, $multipart = false, $timeout = 8) {
    try {
        [$body] = http('https://api.telegram.org/bot' . TELEGRAM_TOKEN . "/$method",
            [CURLOPT_POSTFIELDS => $multipart ? $data : http_build_query($data), CURLOPT_TIMEOUT => $timeout]);
    } catch (Exception $e) {
        // Label Telegram failures so they are not mistaken for ERP failures
        throw new Exception('Telegram ' . lcfirst($e->getMessage()));
    }
    return json_decode($body, true);
}

function sendTypingAction($chat) {
    if ($chat === null || $chat === '') return;
    try {
        tg('sendChatAction', ['chat_id' => $chat, 'action' => 'typing'], false, 2);
    } catch (Throwable $e) {
        // Non-fatal visual feedback only
    }
}

function flushWebhookResponse() {
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    @ignore_user_abort(true);
    while (ob_get_level() > 0) @ob_end_clean();
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Content-Length: 2');
    header('Connection: close');
    echo 'OK';
    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        @litespeed_finish_request();
    } else {
        @flush();
    }
}

function queueDeferredRefresh($hash, $cookie, $dir, array $urls) {
    global $DEFERRED_REFRESH_QUEUE;
    if (!$hash || !$cookie || !$dir || !$urls) return;
    $existing = $DEFERRED_REFRESH_QUEUE[$hash]['urls'] ?? [];
    $merged = array_values(array_unique(array_filter(array_merge($existing, $urls))));
    $DEFERRED_REFRESH_QUEUE[$hash] = ['cookie' => $cookie, 'dir' => $dir, 'urls' => $merged];
}

function warmStudentCacheParallel(array $urls, $cookie, $dir, $timeout = 6) {
    $cleanUrls = array_values(array_unique(array_filter($urls)));
    if (!$cleanUrls || !$cookie || !$dir) return false;
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    $mh = curl_multi_init();
    $handles = [];
    $anyUpdated = false;
    foreach ($cleanUrls as $url) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_ENCODING => '',
            CURLOPT_TCP_NODELAY => true,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_HTTPHEADER => ['Cookie: ' . $cookie],
        ];
        if (defined('CURLOPT_TCP_KEEPALIVE')) $opts[CURLOPT_TCP_KEEPALIVE] = 1;
        curl_setopt_array($ch, $opts);
        curl_multi_add_handle($mh, $ch);
        $handles[$url] = $ch;
    }
    try {
        $running = null;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running > 0 && curl_multi_select($mh, 0.2) === -1) usleep(10000);
        } while ($running > 0 && $status === CURLM_OK);

        foreach ($handles as $url => $ch) {
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $final = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            $html = (string)curl_multi_getcontent($ch);
            if ($code >= 200 && $code < 400 && $html !== '' && !isLoginPage($html, $final)) {
                $tables = array_map('addTotals', parse($html));
                if ($tables) {
                    $cacheFile = $dir . '/cache_' . hash('sha256', $url) . '.json';
                    writeJson($cacheFile, $tables, false);
                    $anyUpdated = true;
                }
            }
        }
    } catch (Throwable $e) {
        logBotError('parallel cache warm', $e);
    } finally {
        foreach ($handles as $ch) {
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }
        curl_multi_close($mh);
    }
    return $anyUpdated;
}

function runDeferredCacheRefreshes() {
    global $DEFERRED_REFRESH_QUEUE;
    if (empty($DEFERRED_REFRESH_QUEUE)) return;
    $queue = $DEFERRED_REFRESH_QUEUE;
    $DEFERRED_REFRESH_QUEUE = [];
    foreach ($queue as $item) {
        warmStudentCacheParallel($item['urls'], $item['cookie'], $item['dir'], 6);
    }
}

$CURRENT_CHAT = null;
$CURRENT_CHATS = null; // when set to an array, say() and sendImage() broadcast to all linked chats
$CURRENT_COOKIE = null;
$CURRENT_USER_DIR = null;

function botDir() { global $CURRENT_USER_DIR; return $CURRENT_USER_DIR ?: BOT_DIR; }

function activeChats() {
    global $CURRENT_CHAT, $CURRENT_CHATS;
    if (is_array($CURRENT_CHATS) && $CURRENT_CHATS) {
        return array_values(array_unique(array_map('strval', $CURRENT_CHATS)));
    }
    $chat = $CURRENT_CHAT ?? (defined('TELEGRAM_CHAT_ID') ? TELEGRAM_CHAT_ID : null);
    return $chat === null ? [] : [(string)$chat];
}

function escHtml($text) {
    return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function sayTo($chat, $text, $parseMode = null) {
    if ($chat === null || $chat === '') return false;
    try {
        $params = ['chat_id' => $chat, 'text' => (string)$text];
        if ($parseMode !== null && $parseMode !== '') {
            $params['parse_mode'] = $parseMode;
        }
        tg('sendMessage', $params);
        return true;
    } catch (Throwable $e) {
        error_log("PBSCERP Telegram sendMessage failed for chat $chat: " . $e->getMessage());
        return false;
    }
}

function say($text, $parseMode = null) {
    foreach (activeChats() as $chat) {
        sayTo($chat, $text, $parseMode);
    }
}

function sayHtml($html) {
    say($html, 'HTML');
}

function logBotError($context, Throwable $e) { error_log('PBSCERP ' . $context . ': ' . $e->getMessage()); }

function isExpired(Throwable $e) { return strpos($e->getMessage(), 'ERP login expired') === 0; }
function failText(Throwable $e) {
    return isExpired($e) ? $e->getMessage() : 'Sorry, I could not fetch that report right now. Please try again later.';
}

function clean($node) { return trim(preg_replace('/\s+/u', ' ', $node->textContent)); }

// Returns a list of tables: ['title'=>, 'cols'=>[], 'rows'=>[[]], 'meta_text'=>]
// Extracts real-time dashboard-level CGPA, active semester SGPA, and per-semester tab SGPAs
// directly from the PBSC ERP "My Results" HTML so the bot never guesses or manually recalculates them.
function extractDashboardGpaMeta($html) {
    $meta = [
        'cgpa' => null,
        'active_sgpa' => null,
        'current_sem' => '',
        'sems_declared' => null,
        'backlogs' => null,
        'sem_sgpas' => [],
        'sem_status' => [],
    ];
    if (!is_string($html) || trim($html) === '') return $meta;

    // Strip scripts/styles and preserve block breaks as " | " so adjacent cards/tabs stay cleanly separated.
    $stripped = preg_replace('/<(script|style|noscript|svg)\b[^>]*>.*?<\/\1>/is', ' ', $html);
    $stripped = preg_replace('/<\/(?:div|p|li|tr|td|th|h[1-6]|section|article|header|footer|button|a|span)\s*>/i', ' | ', (string)$stripped);
    $stripped = preg_replace('/<br\s*\/?>/i', ' | ', (string)$stripped);
    $plain = html_entity_decode(strip_tags((string)$stripped), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = str_replace("\xc2\xa0", ' ', $plain);
    $plain = preg_replace('/[ \t\r\n]+/u', ' ', $plain);
    $plain = preg_replace('/(?:\s*\|\s*){2,}/', ' | ', trim((string)$plain));
    if ($plain === '') return $meta;

    // 1. Official overall CGPA (never match "Cls Avg" or a rank fraction like "2 / 66")
    $cgpaClean = preg_replace('/\b(?:cls\.?|class)\s*(?:avg\.?|average)?\s*(?:sgpa|cgpa|gpa)?\s*[:=\-]?\s*\d+(?:\.\d+)?(?!\s*\/)\b/i', ' ', $plain);
    $cgpaClean = preg_replace('/\b\d+(?:\.\d+)?\s*(?:cls\.?|class)\s*(?:avg\.?|average)?\s*(?:sgpa|cgpa|gpa)?\b/i', ' ', $cgpaClean);
    if (preg_match('/\bcgpa\b(?:\s*\|\s*|\s*[:=\-]\s*|\s+)(\d+(?:\.\d+)?)(?!\s*\/)/i', $cgpaClean, $cm)) {
        $v = (float)$cm[1];
        if ($v > 0.0 && $v <= 10.0) $meta['cgpa'] = round($v, 2);
    } elseif (preg_match('/\b(\d+(?:\.\d+)?)\s*(?:\|\s*)?cgpa\b/i', $cgpaClean, $cm2)) {
        $v = (float)$cm2[1];
        if ($v > 0.0 && $v <= 10.0) $meta['cgpa'] = round($v, 2);
    }

    // 2. Current / active semester number (e.g. "Current Sem: 3" or "Sem 3 Current")
    if (preg_match('/\bcurrent\s*(?:sem(?:i|e)?ster|sem)\s*(?:\|\s*|\s*[:=\-]\s*|\s+)([1-8]|viii|vii|vi|iv|v|iii|ii|i)\b/i', $plain, $csm)) {
        $tok = normalizeSemToken($csm[1]);
        if (ctype_digit($tok)) $meta['current_sem'] = $tok;
    } elseif (preg_match('/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*([1-8]|viii|vii|vi|iv|v|iii|ii|i)\b\s*(?:\|\s*)?current\b/i', $plain, $csm2)) {
        $tok = normalizeSemToken($csm2[1]);
        if (ctype_digit($tok)) $meta['current_sem'] = $tok;
    }

    // 3. Declared semesters & overall backlogs count
    if (preg_match('/\bsems?\s*declared\s*(?:\|\s*|\s*[:=\-]\s*|\s+)(\d{1,2})\b/i', $plain, $sdm)) {
        $meta['sems_declared'] = (int)$sdm[1];
    }
    if (preg_match('/\bbacklogs?\s*(?:\|\s*|\s*[:=\-]\s*|\s+)(\d{1,2})\b/i', $plain, $blm)) {
        $meta['backlogs'] = (int)$blm[1];
    }

    // 4. Per-semester tab SGPAs (e.g. "Sem 1 | Clear | 9.17 SGPA", "Sem 2 | 2 F | 7.59 SGPA", "Sem 3 | Clear | 8.7 SGPA")
    $tabReA = '/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*([1-8]|viii|vii|vi|iv|v|iii|ii|i)\b((?:(?!\b(?:sem(?:i|e)?ster|sem)\b|\bcgpa\b|\bcls\.?\b|\bclass\b).){0,42}?)\b(\d+(?:\.\d+)?)\s*(?:\|\s*)?(?:sgpa|semester\s*gpa)\b/i';
    if (preg_match_all($tabReA, $plain, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $hit) {
            $tok = normalizeSemToken($hit[1]);
            $mid = (string)$hit[2];
            $val = (float)$hit[3];
            if (!ctype_digit($tok) || $val <= 0.0 || $val > 10.0) continue;
            $meta['sem_sgpas'][$tok] = round($val, 2);
            $failCount = 0;
            $isClear = true;
            if (preg_match('/\b(\d+)\s*f\b|\b(\d+)\s*(?:fail|failed|backlogs?)\b/i', $mid, $fm)) {
                $failCount = (int)($fm[1] !== '' ? $fm[1] : ($fm[2] ?? 0));
                if ($failCount > 0) $isClear = false;
            } elseif (preg_match('/\b(?:fail|failed|backlog)\b/i', $mid)) {
                $isClear = false;
            }
            $meta['sem_status'][$tok] = ['passed' => $isClear, 'failed_count' => $failCount];
        }
    }
    $tabReB = '/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*([1-8]|viii|vii|vi|iv|v|iii|ii|i)\b((?:(?!\b(?:sem(?:i|e)?ster|sem)\b|\bcgpa\b|\bcls\.?\b|\bclass\b).){0,42}?)\b(?:sgpa|semester\s*gpa)\s*(?:\|\s*|\s*[:=\-]\s*|\s+)(\d+(?:\.\d+)?)(?!\s*\/)/i';
    if (preg_match_all($tabReB, $plain, $matchesB, PREG_SET_ORDER)) {
        foreach ($matchesB as $hit) {
            $tok = normalizeSemToken($hit[1]);
            $mid = (string)$hit[2];
            $val = (float)$hit[3];
            if (!ctype_digit($tok) || $val <= 0.0 || $val > 10.0 || isset($meta['sem_sgpas'][$tok])) continue;
            $meta['sem_sgpas'][$tok] = round($val, 2);
            $failCount = 0;
            $isClear = true;
            if (preg_match('/\b(\d+)\s*f\b|\b(\d+)\s*(?:fail|failed|backlogs?)\b/i', $mid, $fm)) {
                $failCount = (int)($fm[1] !== '' ? $fm[1] : ($fm[2] ?? 0));
                if ($failCount > 0) $isClear = false;
            } elseif (preg_match('/\b(?:fail|failed|backlog)\b/i', $mid)) {
                $isClear = false;
            }
            $meta['sem_status'][$tok] = ['passed' => $isClear, 'failed_count' => $failCount];
        }
    }
    ksort($meta['sem_sgpas'], SORT_NUMERIC);

    // 5. Active semester SGPA (from KPI strip "9.04 SGPA" or footer "SGPA | 8.70" after stripping Cls Avg & CGPA)
    $sgpaClean = preg_replace('/\b(?:cls\.?|class)\s*(?:avg\.?|average)?\s*(?:sgpa|gpa)?\s*(?:\|\s*|\s*[:=\-]\s*|\s+)\d+(?:\.\d+)?(?!\s*\/)/i', ' ', $plain);
    $sgpaClean = preg_replace('/\b\d+(?:\.\d+)?\s*(?:\|\s*)?(?:cls\.?|class)\s*(?:avg\.?|average)?\s*(?:sgpa|gpa)?\b/i', ' ', $sgpaClean);
    $sgpaClean = preg_replace('/\bcgpa\b(?:\s*\|\s*|\s*[:=\-]\s*|\s+)\d+(?:\.\d+)?(?!\s*\/)/i', ' ', $sgpaClean);
    $sgpaClean = preg_replace('/\b\d+(?:\.\d+)?\s*(?:\|\s*)?cgpa\b/i', ' ', $sgpaClean);
    if ($meta['current_sem'] !== '' && isset($meta['sem_sgpas'][$meta['current_sem']])) {
        $meta['active_sgpa'] = $meta['sem_sgpas'][$meta['current_sem']];
    } elseif (preg_match('/\b(?:sgpa|semester\s*gpa)\s*(?:\|\s*|\s*[:=\-]\s*|\s+)(\d+(?:\.\d+)?)(?!\s*\/)/i', $sgpaClean, $sm)) {
        $v = (float)$sm[1];
        if ($v > 0.0 && $v <= 10.0) $meta['active_sgpa'] = round($v, 2);
    } elseif (preg_match('/\b(\d+(?:\.\d+)?)\s*(?:\|\s*)?(?:sgpa|semester\s*gpa)\b/i', $sgpaClean, $sm2)) {
        $v = (float)$sm2[1];
        if ($v > 0.0 && $v <= 10.0) $meta['active_sgpa'] = round($v, 2);
    }

    return $meta;
}

function parse($html) {
    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($doc);
    $tables = [];
    $dashboardMeta = extractDashboardGpaMeta($html);
    $semRegex = '/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*(?:[1-8](?:st|nd|rd|th)?|viii|vii|vi|iv|v|iii|ii|i)\b|\b(?:[1-8](?:st|nd|rd|th)|viii|vii|vi|iv|v|iii|ii|i)[\s\-_.:]*(?:sem(?:i|e)?ster|sem)\b/i';
    $isGenericTitle = function ($t) {
        $s = trim((string)$t);
        if ($s === '' || containsMultipleSemesters($s)) return true;
        return (bool)preg_match('/^(my\s+results?|results?|exam\s+results?|academic\s+results?|statement\s+of\s+marks|marks\s+(memo|card|sheet)|grade\s+(card|sheet)|dashboard)$/i', $s);
    };

    foreach ($xp->query('//table') as $table) {
        $title = '';
        $cap = $xp->query('./caption', $table);
        if ($cap->length) $title = clean($cap->item(0));

        // First look for nearest preceding heading element (h1..h6) or card/panel header
        if ($title === '') {
            $head = $xp->query('preceding::*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6][1]', $table);
            if ($head->length) $title = clean($head->item(0));
        }

        // Normalize away noisy or multi-semester tab-bar titles grabbed from a preceding heading.
        if ($isGenericTitle($title)) {
            $title = '';
        }

        // First inspect the table itself and its enclosing single-table container (e.g. id="sem3", data-sem="3", aria-labelledby)
        // before looking at outer siblings, so a shared tab bar can never mislabel another semester's table.
        if ($isGenericTitle($title)) {
            $anc = $table;
            for ($d = 0; $d < 5 && $anc; $d++) {
                if ($anc->nodeType === XML_ELEMENT_NODE) {
                    if ($anc !== $table && $xp->query('.//table', $anc)->length > 1) break;
                    foreach (['data-sem', 'data-semester', 'data-tab', 'id', 'aria-label'] as $attr) {
                        $val = trim((string)$anc->getAttribute($attr));
                        if ($val === '' || containsMultipleSemesters($val)) continue;
                        if (($attr === 'data-sem' || $attr === 'data-semester') && preg_match('/^\s*([1-8])\s*$/', $val, $dm)) {
                            $title = 'Semester ' . $dm[1];
                            break 2;
                        }
                        if (preg_match($semRegex, $val, $am)) {
                            $tok = normalizeSemToken($am[0]);
                            if (ctype_digit($tok)) {
                                $title = 'Semester ' . $tok;
                                break 2;
                            }
                        }
                    }
                    $lblBy = trim((string)$anc->getAttribute('aria-labelledby'));
                    if ($lblBy !== '') {
                        foreach (preg_split('/\s+/', $lblBy) as $lid) {
                            $lid = trim($lid);
                            if ($lid === '' || !preg_match('/^[A-Za-z0-9_\-:]+$/', $lid)) continue;
                            $ln = $xp->query('//*[@id="' . $lid . '"]');
                            if ($ln && $ln->length > 0) {
                                $lt = clean($ln->item(0));
                                if ($lt !== '' && !containsMultipleSemesters($lt) && preg_match($semRegex, $lt, $lm)) {
                                    $tok = normalizeSemToken($lm[0]);
                                    if (ctype_digit($tok)) {
                                        $title = 'Semester ' . $tok;
                                        break 2;
                                    }
                                }
                            }
                        }
                    }
                }
                $anc = $anc->parentNode;
            }
        }

        // If title is missing or generic (e.g. "My Results"), scan nearby preceding DOM nodes for a SINGLE-semester label (never a multi-sem tab bar).
        if ($isGenericTitle($title)) {
            $nearSem = '';
            $node = $table;
            for ($depth = 0; $depth < 4 && $node; $depth++) {
                if ($node !== $table && $node->nodeType === XML_ELEMENT_NODE && $xp->query('.//table', $node)->length > 1) break;
                $sib = $node->previousSibling;
                $checked = 0;
                while ($sib && $checked < 8) {
                    if ($sib->nodeType === XML_ELEMENT_NODE) {
                        $txt = clean($sib);
                        $cls = strtolower((string)$sib->getAttribute('class'));
                        if ($txt !== '' && strlen($txt) <= 120 && !containsMultipleSemesters($txt)) {
                            if (preg_match($semRegex, $txt, $sm)) {
                                $nearSem = $txt;
                                break 2;
                            }
                            if ($nearSem === '' && (strpos($cls, 'card-header') !== false || strpos($cls, 'panel-heading') !== false || strpos($cls, 'box-header') !== false || strpos($cls, 'title') !== false)) {
                                $nearSem = $txt;
                            }
                        }
                        $checked++;
                    }
                    $sib = $sib->previousSibling;
                }
                $node = $node->parentNode;
            }
            if ($nearSem !== '' && !containsMultipleSemesters($nearSem)) $title = $nearSem;
        }

        // Capture brief summary/KPI text immediately after AND immediately before the table
        // (PBSC dashboard puts "8.70 SGPA | 8.46 CGPA | 6 / 66 Rank" ABOVE the table and "SGPA | 8.7 | Cls: 6.61" BELOW it).
        $metaParts = [];
        $metaRegex = '/\b(sgpa|cgpa|gpa|percentage|percent|total\s*credits|totals?|result\s*[:\-]|passed|failed|backlogs?)\b|\/\s*(?:[2-9]\d{2}|1\d{3})\b/i';
        $metaNode = $table;
        for ($d = 0; $d < 2 && $metaNode; $d++) {
            $next = $metaNode->nextSibling;
            $seen = 0;
            while ($next && $seen < 4) {
                if ($next->nodeType === XML_ELEMENT_NODE) {
                    $tag = strtolower($next->nodeName);
                    if ($tag === 'table') break;
                    $nt = clean($next);
                    if ($nt !== '' && strlen($nt) <= 260 && preg_match($metaRegex, $nt)) {
                        $metaParts[] = $nt;
                    }
                    $seen++;
                }
                $next = $next->nextSibling;
            }
            $metaNode = $metaNode->parentNode;
        }
        $preMetaNode = $table;
        for ($d = 0; $d < 2 && $preMetaNode; $d++) {
            $prev = $preMetaNode->previousSibling;
            $seen = 0;
            while ($prev && $seen < 4) {
                if ($prev->nodeType === XML_ELEMENT_NODE) {
                    $tag = strtolower($prev->nodeName);
                    if ($tag === 'table') break;
                    $pt = clean($prev);
                    if ($pt !== '' && strlen($pt) <= 260 && !containsMultipleSemesters($pt) && preg_match('/\b(sgpa|semester\s*gpa|passed|failed)\b/i', $pt)) {
                        $metaParts[] = $pt;
                    }
                    $seen++;
                }
                $prev = $prev->previousSibling;
            }
            $preMetaNode = $preMetaNode->parentNode;
        }
        $metaText = implode(' | ', array_unique($metaParts));

        $cols = []; $rows = [];
        $bannerSem = '';
        foreach ($xp->query('./tr | ./thead/tr | ./tbody/tr | ./tfoot/tr', $table) as $tr) {
            $cellNodes = $xp->query('./th | ./td', $tr);
            $cells = [];
            foreach ($cellNodes as $c) {
                $cells[] = clean($c);
                for ($n = (int)$c->getAttribute('colspan'); $n > 1; $n--) $cells[] = '';
            }
            $nonEmpty = array_values(array_filter($cells, function ($v) { return trim((string)$v) !== ''; }));
            if (!$nonEmpty) continue;

            // Detect single-cell semester banner rows inside the table (e.g. <tr><td colspan="6">Semester 3</td></tr>).
            if (count($nonEmpty) === 1 && $cellNodes->length === 1 && preg_match($semRegex, $nonEmpty[0]) && strlen($nonEmpty[0]) <= 80) {
                if ($bannerSem === '') $bannerSem = $nonEmpty[0];
                if ($cols) $rows[] = $cells; // preserve for multi-semester splitting when table has headers already
                continue;
            }

            if (!$cols && $xp->query('./td', $tr)->length === 0) { $cols = $cells; continue; }
            // Also detect a text-only header row inside <tbody> if the table omitted <th>.
            if (!$cols && count($nonEmpty) >= 3 && preg_match('/\b(subject|course|paper|code|marks|grade|credit|held|attended|sem(?:i|e)?ster)\b/i', implode(' ', $nonEmpty))) {
                $cols = $cells;
                continue;
            }
            $rows[] = $cells;
        }
        if ($isGenericTitle($title) && $bannerSem !== '') {
            $title = $bannerSem;
        }
        if (!$rows) continue;
        $width = max(count($cols), max(array_map('count', $rows)));
        $cols = array_pad($cols, $width, '');
        foreach ($rows as &$r) $r = array_pad($r, $width, '');
        unset($r);
        if ($isGenericTitle($title)) {
            $inferredSem = inferTableSemesterFromRows($rows);
            if ($inferredSem !== '') $title = 'Semester ' . $inferredSem;
        }
        $tables[] = [
            'title' => $title,
            'cols' => $cols,
            'rows' => $rows,
            'meta_text' => $metaText,
            'dashboard_meta' => $dashboardMeta,
            'parser_version' => 2,
        ];
    }
    // Only apply active current_sem fallback when the HTML contains a single table;
    // never stamp multiple semester tables (Sem 1, Sem 2, Sem 3) with the same current_sem label.
    if (count($tables) === 1 && $isGenericTitle($tables[0]['title']) && !empty($dashboardMeta['current_sem'])) {
        $tables[0]['title'] = 'Semester ' . $dashboardMeta['current_sem'];
    }
    return $tables;
}

function find($cols, $regex, $skip = null) {
    foreach ($cols as $i => $c)
        if (preg_match($regex, $c) && !($skip && preg_match($skip, $c))) return $i;
    return null;
}
function pct($a, $h) { return $h > 0 ? number_format($a * 100 / $h, 1) . '%' : '-'; }
function status($a, $h) { return $h > 0 ? ($a * 100 / $h >= MIN_PERCENT ? 'Good' : 'Needs Improvement') : '-'; }
function parseAttNum($val) {
    $s = str_replace(',', '', trim((string)$val));
    if ($s === '' || $s === '-') return 0.0;
    if (preg_match('/^\s*(\d+(?:\.\d+)?)/', $s, $m)) return (float)$m[1];
    return 0.0;
}
function parseAttPair($heldRaw, $attRaw, $absentRaw = null) {
    $h = parseAttNum($heldRaw);
    $a = parseAttNum($attRaw);
    $attStr = str_replace(',', '', trim((string)$attRaw));
    if (preg_match('/^(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/', $attStr, $m)) {
        $a = (float)$m[1];
        if ($h <= 0) $h = (float)$m[2];
    }
    if ($h > 0 && $a == 0.0 && $absentRaw !== null && !preg_match('/\d/', trim((string)$attRaw))) {
        $abStr = str_replace(',', '', trim((string)$absentRaw));
        if (preg_match('/^\d+(?:\.\d+)?$/', $abStr)) {
            $a = max(0.0, $h - (float)$abStr);
        }
    }
    return [$h, $a];
}
function isSummaryTotalRow(array $r) {
    $checked = 0;
    foreach ($r as $val) {
        $t = trim((string)$val);
        if ($t === '') continue;
        if (preg_match('/^(?:grand\s*|sub\s*)?(?:totals?|overall)(?:\s*attendance)?\s*[:\-→⇒➜>]*$/iu', $t)) {
            return true;
        }
        $checked++;
        if ($checked >= 3) break;
    }
    return false;
}
function heldCol($cols) {
    return find($cols, '/\b(held|conducted|total\s*(classes?|periods?|hours?|sessions?)|classes?\s*held|no\.?\s*of\s*classes?|max\s*(classes?|periods?))\b|^\s*total\s*$/i', '/%|percent|absent|attended|present|not\s*(attended|present)|unattended|missed/i');
}
function attCol($cols) {
    return find($cols, '/\b(attended|att\.?|present|done)\b/i', '/%|percent|absent|not\s*(attended|present)|unattended|missed|total\s*(held|conducted|class|period|hour)|date|subject|course|name|title/i');
}

// Adds %, Status and a Total row when "held" and "attended" columns exist.
function addTotals(array $t) {
    $skip = '/%|percent/i';
    $h = heldCol($t['cols']);
    $a = attCol($t['cols']);
    if ($h === null || $a === null) return $t;
    $ab = find($t['cols'], '/absent/i', $skip);
    $p = find($t['cols'], '/%|percent/i');
    $s = find($t['cols'], '/status/i');
    if ($p === null) { $p = count($t['cols']); $t['cols'][] = '%'; }
    if ($s === null) { $s = count($t['cols']); $t['cols'][] = 'Status'; }
    $rows = []; $held = 0; $att = 0;
    foreach ($t['rows'] as $r) {
        if (isSummaryTotalRow($r)) continue;
        $r = array_pad($r, count($t['cols']), '');
        [$rh, $ra] = parseAttPair($r[$h] ?? '', $r[$a] ?? '', $ab !== null ? ($r[$ab] ?? null) : null);
        $held += $rh; $att += $ra;
        if ($r[$p] === '') $r[$p] = pct($ra, $rh);
        if ($r[$s] === '') $r[$s] = status($ra, $rh);
        $rows[] = $r;
    }
    $total = array_fill(0, count($t['cols']), '');
    $label = ($h === 0 || $a === 0) ? count($total) - 1 : 0;
    $total[$label] = 'Total';
    $total[$h] = (string)$held; $total[$a] = (string)$att;
    if ($ab !== null) $total[$ab] = (string)max(0, $held - $att);
    $total[$p] = pct($att, $held); $total[$s] = status($att, $held);
    $rows[] = $total;
    $t['rows'] = $rows;
    return $t;
}

function cookieStringToArray($cookieStr) {
    $jar = [];
    foreach (explode(';', (string)$cookieStr) as $part) {
        $part = trim($part);
        if ($part === '' || strpos($part, '=') === false) continue;
        [$n, $v] = explode('=', $part, 2);
        $n = trim($n);
        if ($n !== '') $jar[$n] = trim($v);
    }
    return $jar;
}

function cookieArrayToString(array $jar) {
    $parts = [];
    foreach ($jar as $n => $v) {
        if ($n !== '' && $v !== '') $parts[] = "$n=$v";
    }
    return implode('; ', $parts);
}

function resolveUrl($base, $relative) {
    $relative = trim((string)$relative);
    if ($relative === '' || $relative === '#') return $base;
    if (preg_match('#^https?://#i', $relative)) return $relative;
    $parts = parse_url($base);
    if (!$parts || empty($parts['scheme']) || empty($parts['host'])) return $relative;
    $scheme = $parts['scheme'];
    $origin = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if (strpos($relative, '//') === 0) return $scheme . ':' . $relative;
    $basePath = $parts['path'] ?? '/';
    if (strpos($relative, '?') === 0) return $origin . $basePath . $relative;
    if (strpos($relative, '/') === 0) return $origin . $relative;

    $dir = preg_replace('#/[^/]*$#', '/', $basePath);
    $rawPath = $dir . $relative;
    $query = '';
    if (strpos($rawPath, '?') !== false) {
        [$rawPath, $query] = explode('?', $rawPath, 2);
        $query = '?' . $query;
    }
    $segments = [];
    foreach (explode('/', $rawPath) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') array_pop($segments);
        else $segments[] = $seg;
    }
    return $origin . '/' . implode('/', $segments) . $query;
}

// Follows HTTP redirects manually so session cookies issued on a 302 login response are preserved.
function httpWithCookies($url, array $opt, array &$jar, $maxRedirects = 8) {
    $current = $url;
    $reqOpt = $opt;
    $reqOpt[CURLOPT_FOLLOWLOCATION] = false;
    $headers = $reqOpt[CURLOPT_HTTPHEADER] ?? [];
    $headers[] = 'User-Agent: Mozilla/5.0 (compatible; PBSCERP-Bot/1.0)';
    $reqOpt[CURLOPT_HTTPHEADER] = $headers;

    for ($hop = 0; $hop <= $maxRedirects; $hop++) {
        $cookieStr = cookieArrayToString($jar);
        if ($cookieStr !== '') $reqOpt[CURLOPT_COOKIE] = $cookieStr;
        else unset($reqOpt[CURLOPT_COOKIE]);

        $meta = [];
        [$body, $final, $set] = http($current, $reqOpt, $meta);
        foreach ($meta['deleted'] ?? [] as $name => $unused) unset($jar[$name]);
        foreach ($set as $name => $val) if ($val !== '') $jar[$name] = $val;

        $code = (int)($meta['code'] ?? 0);
        $loc = trim((string)($meta['location'] ?? ''));
        if ($code >= 300 && $code < 400 && $loc !== '' && $hop < $maxRedirects) {
            $next = resolveUrl($final ?: $current, $loc);
            if ($code === 301 || $code === 302 || $code === 303) {
                unset($reqOpt[CURLOPT_POST], $reqOpt[CURLOPT_POSTFIELDS]);
                $reqOpt[CURLOPT_HTTPGET] = true;
                $filtered = [];
                foreach ($reqOpt[CURLOPT_HTTPHEADER] as $h) {
                    if (stripos($h, 'Content-Type:') === 0 || stripos($h, 'Content-Length:') === 0) continue;
                    $filtered[] = $h;
                }
                $reqOpt[CURLOPT_HTTPHEADER] = $filtered;
            }
            $current = $next;
            continue;
        }
        return [$body, $final ?: $current, $set];
    }
    throw new Exception('Too many redirects while contacting the ERP.');
}

// Detects an actual login page without false positives from authenticated "change password" modals.
function isLoginPage($html, $finalUrl) {
    $loginPath = '';
    if (defined('LOGIN_URL') && LOGIN_URL !== '') {
        $loginPath = strtolower(rtrim((string)(parse_url(LOGIN_URL, PHP_URL_PATH) ?? ''), '/'));
    }
    $finalPath = strtolower(rtrim((string)(parse_url((string)$finalUrl, PHP_URL_PATH) ?? ''), '/'));
    if (preg_match('/change[-_]?password|reset[-_]?password/i', $finalPath)) return false;
    $hasPassword = (bool)preg_match('/type=["\']?password\b/i', (string)$html);
    if (!$hasPassword) {
        $trimBody = trim((string)$html);
        // Do not treat JSON success payloads or JS/meta redirect stubs as failed login pages.
        if (preg_match('/<meta[^>]+http-equiv=["\']?refresh|window\.location|location\.href|location\.replace/i', $trimBody)) {
            return false;
        }
        $json = json_decode($trimBody, true);
        if (is_array($json)) {
            $okFlag = $json['success'] ?? $json['ok'] ?? null;
            $statusStr = strtolower((string)($json['status'] ?? ''));
            if ($okFlag === true || $okFlag === 1 || in_array($statusStr, ['ok', 'success', 'true', '1'], true)) {
                return false;
            }
            if ($okFlag === false || $okFlag === 0 || in_array($statusStr, ['error', 'fail', 'failed', 'invalid', 'false', '0'], true)) {
                return true;
            }
        }
        return $loginPath !== '' && $finalPath !== '' && $finalPath === $loginPath;
    }

    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($doc);
    $rollField = defined('LOGIN_ROLL_FIELD') ? strtolower((string)LOGIN_ROLL_FIELD) : '';
    $passField = defined('LOGIN_PASSWORD_FIELD') ? strtolower((string)LOGIN_PASSWORD_FIELD) : '';

    foreach ($xp->query('//form') as $form) {
        $hasPassInput = false;
        $hasRollOrUserInput = false;
        $action = strtolower((string)$form->getAttribute('action'));
        if (preg_match('/change[-_]?password|reset[-_]?password/i', $action)) continue;
        foreach ($xp->query('.//input', $form) as $input) {
            $type = strtolower(trim((string)$input->getAttribute('type')));
            $name = strtolower(trim((string)$input->getAttribute('name')));
            if ($type === 'password' || ($passField !== '' && $name === $passField)) {
                $hasPassInput = true;
            } elseif (!in_array($type, ['hidden', 'submit', 'button', 'reset', 'checkbox', 'radio', 'image', 'file'], true)) {
                if (($rollField !== '' && $name === $rollField) || in_array($type, ['', 'text', 'email', 'number', 'tel'], true)) {
                    $hasRollOrUserInput = true;
                }
            }
        }
        if ($hasPassInput && ($hasRollOrUserInput || preg_match('/login|signin|sign-in/i', $action))) {
            return true;
        }
    }

    if ($loginPath !== '' && $finalPath === $loginPath) return true;
    return false;
}

// Extracts the login form action URL, default hidden/select fields, and all <select> options (for batch year matching).
function extractLoginForm($html, $pageUrl) {
    $actionUrl = $pageUrl;
    $fields = [];
    $selectOptions = [];
    $formFound = false;
    $hasCsrf = false;
    $rollField = defined('LOGIN_ROLL_FIELD') ? (string)LOGIN_ROLL_FIELD : '';
    $passField = defined('LOGIN_PASSWORD_FIELD') ? (string)LOGIN_PASSWORD_FIELD : '';

    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($doc);

    $detectedRollField = '';
    $detectedPassField = '';
    $firstUserInput = '';

    $chosenForm = null;
    foreach ($xp->query('//form') as $form) {
        $hasPass = false;
        $hasRoll = false;
        foreach ($xp->query('.//input', $form) as $input) {
            $type = strtolower(trim((string)$input->getAttribute('type')));
            $name = (string)$input->getAttribute('name');
            if ($type === 'password' || ($passField !== '' && strcasecmp($name, $passField) === 0)) $hasPass = true;
            if ($rollField !== '' && strcasecmp($name, $rollField) === 0) $hasRoll = true;
        }
        if ($hasPass && $hasRoll) { $chosenForm = $form; break; }
        if ($hasPass && $chosenForm === null) $chosenForm = $form;
    }

    if ($chosenForm !== null) {
        $formFound = true;
        $action = trim((string)$chosenForm->getAttribute('action'));
        if ($action !== '') $actionUrl = resolveUrl($pageUrl, $action);

        $submitAdded = false;
        foreach ($xp->query('.//input', $chosenForm) as $input) {
            if ($input->hasAttribute('disabled')) continue;
            $name = (string)$input->getAttribute('name');
            if ($name === '') continue;
            $type = strtolower(trim((string)$input->getAttribute('type')));
            $value = (string)$input->getAttribute('value');
            if ($type === 'hidden' && preg_match('/csrf|token|viewstate|eventvalidation|authenticity|nonce/i', $name)) {
                $hasCsrf = true;
            }
            if ($type === 'password') {
                if ($detectedPassField === '') $detectedPassField = $name;
                continue;
            }
            if ($type === 'reset' || $type === 'file') continue;
            if ($type === 'checkbox' || $type === 'radio') {
                if ($input->hasAttribute('checked')) $fields[$name] = $value === '' ? 'on' : $value;
                continue;
            }
            if ($type === 'submit' || $type === 'button' || $type === 'image') {
                if (!$submitAdded) {
                    $fields[$name] = $value;
                    $submitAdded = true;
                }
                continue;
            }
            if ($rollField !== '' && strcasecmp($name, $rollField) === 0) {
                $detectedRollField = $name;
            } elseif ($firstUserInput === '' && in_array($type, ['', 'text', 'email', 'number', 'tel'], true)) {
                $firstUserInput = $name;
            }
            if (!array_key_exists($name, $fields) || $type === 'hidden') {
                $fields[$name] = $value;
            }
        }
        if ($detectedRollField === '' && $firstUserInput !== '') $detectedRollField = $firstUserInput;

        if (!$submitAdded) {
            foreach ($xp->query('.//button', $chosenForm) as $btn) {
                if ($btn->hasAttribute('disabled')) continue;
                $name = (string)$btn->getAttribute('name');
                if ($name === '') continue;
                $type = strtolower(trim((string)$btn->getAttribute('type')));
                if ($type !== '' && $type !== 'submit') continue;
                $fields[$name] = $btn->hasAttribute('value') ? (string)$btn->getAttribute('value') : '';
                break;
            }
        }

        foreach ($xp->query('.//select', $chosenForm) as $select) {
            if ($select->hasAttribute('disabled')) continue;
            $name = (string)$select->getAttribute('name');
            if ($name === '') continue;
            $options = [];
            $selectedNonEmpty = null;
            $firstNonEmpty = null;
            $firstAny = null;
            foreach ($xp->query('.//option', $select) as $opt) {
                if ($opt->hasAttribute('disabled')) continue;
                $val = $opt->hasAttribute('value') ? (string)$opt->getAttribute('value') : clean($opt);
                $label = clean($opt);
                $isSelected = $opt->hasAttribute('selected');
                $options[] = ['value' => $val, 'label' => $label, 'selected' => $isSelected];
                if ($firstAny === null) $firstAny = $val;
                if (trim($val) !== '') {
                    if ($firstNonEmpty === null) $firstNonEmpty = $val;
                    if ($isSelected && $selectedNonEmpty === null) $selectedNonEmpty = $val;
                }
            }
            $selectOptions[$name] = $options;
            if ($selectedNonEmpty !== null) $fields[$name] = $selectedNonEmpty;
            elseif ($firstNonEmpty !== null) $fields[$name] = $firstNonEmpty;
            elseif ($firstAny !== null) $fields[$name] = $firstAny;
        }
    } elseif (preg_match('/<input[^>]+name=["\']([^"\']*token[^"\']*)["\'][^>]*value=["\']([^"\']*)["\']/i', $html, $m)) {
        $fields[$m[1]] = $m[2];
        $hasCsrf = true;
    }

    if (defined('LOGIN_EXTRA_FIELDS') && is_array(LOGIN_EXTRA_FIELDS)) {
        foreach (LOGIN_EXTRA_FIELDS as $k => $v) $fields[$k] = $v;
    }

    return [$actionUrl, $fields, $selectOptions, $formFound, $hasCsrf, $detectedRollField, $detectedPassField];
}

// Extracts a short, safe error snippet from an ERP login response for server-side logs and error classification.
function extractLoginErrorSnippet($html) {
    $text = '';
    if (trim((string)$html) !== '') {
        libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        $xp = new DOMXPath($doc);
        $nodes = $xp->query('//*[contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"alert") or contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"error") or contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"danger") or contains(translate(@class,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"msg") or contains(translate(@id,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"error") or contains(translate(@id,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz"),"msg")]');
        foreach ($nodes as $n) {
            $t = clean($n);
            if ($t !== '' && strlen($t) <= 220) {
                $text = $t;
                break;
            }
        }
        if ($text === '') {
            $plain = trim(preg_replace('/\s+/u', ' ', strip_tags(preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', ' ', (string)$html))));
            if (preg_match('/[^.!?]*(?:invalid|incorrect|wrong|batch|captcha|expired|mismatch|not found|required|failed)[^.!?]*/i', $plain, $m)) {
                $text = trim($m[0]);
            }
        }
    }
    return substr($text, 0, 180);
}

// Infers candidate batch/year <select> overrides (e.g. roll "253337P" -> batch option containing "2025").
function buildBatchFieldOverrides($roll, array $selectOptions, array $fields, array $savedExtra = []) {
    $pinned = (defined('LOGIN_EXTRA_FIELDS') && is_array(LOGIN_EXTRA_FIELDS)) ? LOGIN_EXTRA_FIELDS : [];
    $normRoll = normalizeRoll($roll);
    $twoDigit = '';
    $fourDigit = '';
    if (preg_match('/^(\d{2})/', $normRoll, $m)) {
        $twoDigit = $m[1];
        $fourDigit = '20' . $twoDigit;
    }

    $batchField = null;
    $batchOpts = [];
    foreach ($selectOptions as $name => $opts) {
        if (array_key_exists($name, $pinned)) continue;
        $hasYears = false;
        foreach ($opts as $o) {
            if (preg_match('/\b20[12]\d\b/', $o['value'] . ' ' . $o['label'])) { $hasYears = true; break; }
        }
        if (preg_match('/batch|year|admit|session|acad/i', $name) || $hasYears) {
            $batchField = $name;
            $batchOpts = $opts;
            break;
        }
    }

    if ($batchField === null) {
        return [$savedExtra ? $savedExtra : []];
    }

    $orderedVals = [];
    $seen = [];
    $push = function ($val) use (&$orderedVals, &$seen) {
        $val = (string)$val;
        if (trim($val) === '' || isset($seen[$val])) return;
        $seen[$val] = true;
        $orderedVals[] = $val;
    };

    // 1. Saved working value from a prior successful login
    if (isset($savedExtra[$batchField])) $push($savedExtra[$batchField]);
    // 2. Option matching roll prefix year (e.g. 253337P -> 2025)
    if ($fourDigit !== '') {
        foreach ($batchOpts as $o) {
            if (strpos($o['value'], $fourDigit) !== false || strpos($o['label'], $fourDigit) !== false
                || trim($o['value']) === $twoDigit || trim($o['label']) === $twoDigit) {
                $push($o['value']);
            }
        }
    }
    // 3. Default/selected non-empty option on the form
    if (isset($fields[$batchField])) $push($fields[$batchField]);
    // 4. Other non-empty options in the dropdown (newest/remaining)
    foreach ($batchOpts as $o) $push($o['value']);

    if (!$orderedVals) return [[]];
    $overrides = [];
    foreach (array_slice($orderedVals, 0, 5) as $val) {
        $overrides[] = [$batchField => $val];
    }
    return $overrides;
}

// Builds deduplicated roll/password attempts so identical roll & password values work regardless of casing.
function loginCredentialCandidates($roll, $password, $rawRoll = null) {
    $candidates = [];
    $seen = [];
    $add = function ($r, $p) use (&$candidates, &$seen) {
        $r = (string)$r;
        $p = (string)$p;
        if ($r === '' || $p === '') return;
        $key = $r . "\0" . $p;
        if (isset($seen[$key])) return;
        $seen[$key] = true;
        $candidates[] = [$r, $p];
    };

    $rawRollTrimmed = $rawRoll !== null ? trim((string)$rawRoll) : '';
    $normRoll = normalizeRoll($roll);
    $lowerRoll = strtolower($normRoll);

    if ($rawRollTrimmed !== '') $add($rawRollTrimmed, $password);
    $add($roll, $password);
    $add($normRoll, $password);
    $add($lowerRoll, $password);

    $rawRollNoSpace = preg_replace('/\s+/', '', $rawRollTrimmed);
    $sameAsRoll = ($normRoll !== '' && strcasecmp($normRoll, $password) === 0)
        || ($rawRollNoSpace !== '' && strcasecmp($rawRollNoSpace, $password) === 0);
    if ($sameAsRoll) {
        if ($rawRollTrimmed !== '') $add($rawRollTrimmed, $rawRollTrimmed);
        $add($normRoll, $normRoll);
        $add($lowerRoll, $lowerRoll);
    }

    return $candidates;
}

function getTables($url, $forceRefresh = false, $allowStale = false, $freshSeconds = CACHE_SECONDS, $studentHash = null) {
    global $CURRENT_COOKIE;
    if (!$CURRENT_COOKIE && defined('COOKIE')) $CURRENT_COOKIE = COOKIE;
    if (!$CURRENT_COOKIE) throw new Exception('COOKIE is missing from config.php.');
    $dir = botDir();
    $cacheKey = hash('sha256', $url);
    $cacheFile = $dir . '/cache_' . $cacheKey . '.json';
    $resPageUrl = botPages()['Results'] ?? '';
    $isResultsPage = ($resPageUrl !== '' && $url === $resPageUrl);
    if (!$forceRefresh && is_file($cacheFile)) {
        $age = time() - (int)@filemtime($cacheFile);
        if ($age <= $freshSeconds || ($allowStale && $age <= STALE_CACHE_SECONDS)) {
            $cached = json_decode((string)@file_get_contents($cacheFile), true);
            $hasFreshSchema = !$isResultsPage || (is_array($cached) && isset($cached[0]['dashboard_meta']) && (int)($cached[0]['parser_version'] ?? 0) >= 2);
            if (is_array($cached) && $cached && $hasFreshSchema) {
                if ($age > $freshSeconds && $allowStale && $studentHash) {
                    queueDeferredRefresh($studentHash, $CURRENT_COOKIE, $dir, [$url]);
                }
                return $cached;
            }
        }
    }
    $jar = cookieStringToArray($CURRENT_COOKIE);
    [$html, $final] = httpWithCookies($url, [], $jar);
    if (isLoginPage($html, $final)) {
        // The session died - try to silently log back in with the saved password before giving up.
        $fresh = tryAutoRelogin();
        if ($fresh === null) {
            throw new Exception('ERP login expired. Send /start and register again.');
        }
        $CURRENT_COOKIE = $fresh;
        $jar = cookieStringToArray($CURRENT_COOKIE);
        [$html, $final] = httpWithCookies($url, [], $jar);
        if (isLoginPage($html, $final)) {
            throw new Exception('ERP login expired and automatic re-login failed. Your saved password may be outdated - send /start and register again.');
        }
    }
    $tables = array_map('addTotals', parse($html));
    if (!$tables) throw new Exception('No table found on the page.');

    // The ERP may rotate the session cookie on every request; only re-encrypt & write when it actually changes.
    $fresh = cookieArrayToString($jar);
    if ($fresh !== '' && $fresh !== $CURRENT_COOKIE) {
        $CURRENT_COOKIE = $fresh;
        saveCurrentCookie($CURRENT_COOKIE);
    }

    writeJson($cacheFile, $tables, false);
    return $tables;
}

// Merges renewed Set-Cookie values into an existing Cookie header string.
function mergeCookie($cookie, array $set) {
    $jar = cookieStringToArray($cookie);
    foreach ($set as $name => $value) {
        if ($value === '') continue;
        $jar[$name] = $value;
    }
    return cookieArrayToString($jar);
}

// Logs in with a roll number + password (including when both are the exact same code),
// automatically handling batch-year dropdowns and returning a Cookie header string.
function erpLogin($roll, $password, $rawRoll = null, &$usedRoll = null, &$usedPassword = null, array $savedExtra = [], &$usedExtra = null, &$diag = null) {
    if (!defined('LOGIN_URL') || LOGIN_URL === '' || !defined('LOGIN_ROLL_FIELD') || LOGIN_ROLL_FIELD === '' || !defined('LOGIN_PASSWORD_FIELD') || LOGIN_PASSWORD_FIELD === '') {
        throw new Exception('ERP login config (LOGIN_URL, LOGIN_ROLL_FIELD, LOGIN_PASSWORD_FIELD) is missing from config.php.');
    }

    $candidates = loginCredentialCandidates($roll, $password, $rawRoll);
    $initialJar = [];
    [$initialPage, $initialPageUrl] = httpWithCookies(LOGIN_URL, [], $initialJar);
    [$actionUrl, $baseFields, $selectOptions, $formFound, $hasCsrf, $detectedRollField, $detectedPassField] = extractLoginForm($initialPage, $initialPageUrl ?: LOGIN_URL);
    $batchOverrides = buildBatchFieldOverrides($roll, $selectOptions, $baseFields, $savedExtra);

    // Prefer the HTML form's actual roll/password input names when config.php has a mismatched field name.
    $effectiveRollField = ($detectedRollField !== '' && !array_key_exists(LOGIN_ROLL_FIELD, $baseFields)) ? $detectedRollField : LOGIN_ROLL_FIELD;
    $effectivePassField = ($detectedPassField !== '' && strcasecmp(LOGIN_PASSWORD_FIELD, $detectedPassField) !== 0) ? $detectedPassField : LOGIN_PASSWORD_FIELD;
    if ($effectiveRollField !== LOGIN_ROLL_FIELD) {
        error_log('PBSCERP warning: LOGIN_ROLL_FIELD="' . LOGIN_ROLL_FIELD . '" not found in form; using "' . $effectiveRollField . '" instead.');
    }
    if ($effectivePassField !== LOGIN_PASSWORD_FIELD) {
        error_log('PBSCERP warning: LOGIN_PASSWORD_FIELD="' . LOGIN_PASSWORD_FIELD . '" does not match form password input; using "' . $effectivePassField . '" instead.');
    }

    $attempts = [];
    $seenAttempts = [];
    $addAttempt = function ($r, $p, array $extra) use (&$attempts, &$seenAttempts) {
        $key = $r . "\0" . $p . "\0" . json_encode($extra);
        if (isset($seenAttempts[$key]) || count($attempts) >= 4) return;
        $seenAttempts[$key] = true;
        $attempts[] = [$r, $p, $extra];
    };

    // Prioritize exact typed credentials across batch dropdown options first, then case variants on best batch.
    if ($candidates) {
        [$primaryRoll, $primaryPass] = $candidates[0];
        foreach ($batchOverrides as $extra) $addAttempt($primaryRoll, $primaryPass, $extra);
        foreach (array_slice($candidates, 1) as [$tryRoll, $tryPassword]) {
            $addAttempt($tryRoll, $tryPassword, $batchOverrides[0]);
        }
    }

    $lastUrl = $actionUrl;
    $lastErr = '';
    $lastFieldNames = array_keys($baseFields);
    $triedBatches = [];
    foreach ($attempts as $idx => [$tryRoll, $tryPassword, $extra]) {
        if ($idx === 0 || $hasCsrf) {
            if ($idx === 0) {
                $jar = $initialJar;
                $pageUrl = $initialPageUrl ?: LOGIN_URL;
                $curActionUrl = $actionUrl;
                $fields = $baseFields;
            } else {
                $jar = [];
                [$freshPage, $pageUrl] = httpWithCookies(LOGIN_URL, [], $jar);
                [$curActionUrl, $fields, , , , $freshRollField, $freshPassField] = extractLoginForm($freshPage, $pageUrl ?: LOGIN_URL);
                if ($freshRollField !== '' && !array_key_exists(LOGIN_ROLL_FIELD, $fields)) $effectiveRollField = $freshRollField;
                if ($freshPassField !== '' && strcasecmp(LOGIN_PASSWORD_FIELD, $freshPassField) !== 0) $effectivePassField = $freshPassField;
            }
        } else {
            $jar = $initialJar;
            $pageUrl = $initialPageUrl ?: LOGIN_URL;
            $curActionUrl = $actionUrl;
            $fields = $baseFields;
        }

        foreach ($extra as $k => $v) $fields[$k] = $v;
        $fields[$effectiveRollField] = $tryRoll;
        $fields[$effectivePassField] = $tryPassword;
        if ($extra) $triedBatches[] = json_encode($extra);
        $lastFieldNames = array_keys($fields);

        $originParts = parse_url($pageUrl);
        $postHeaders = [
            'Content-Type: application/x-www-form-urlencoded',
            'Referer: ' . $pageUrl,
        ];
        if (!empty($originParts['scheme']) && !empty($originParts['host'])) {
            $postHeaders[] = 'Origin: ' . $originParts['scheme'] . '://' . $originParts['host'] . (isset($originParts['port']) ? ':' . $originParts['port'] : '');
        }

        [$body, $final] = httpWithCookies($curActionUrl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
            CURLOPT_HTTPHEADER => $postHeaders,
        ], $jar);

        $lastUrl = $final ?: $curActionUrl;
        $finalPath = strtolower((string)(parse_url($lastUrl, PHP_URL_PATH) ?? ''));
        if (preg_match('/change[-_]?password|reset[-_]?password/', $finalPath)) {
            $diag = [
                'url' => $lastUrl,
                'form' => $formFound ? 'yes' : 'no',
                'fields' => implode(',', $lastFieldNames),
                'selects' => implode(',', array_keys($selectOptions)),
                'batch_tried' => implode(',', array_unique($triedBatches)),
                'err' => 'Redirected to password change page',
            ];
            throw new Exception('ERP login failed: password change required.');
        }

        if (!isLoginPage($body, $final)) {
            $usedRoll = $tryRoll;
            $usedPassword = $tryPassword;
            $usedExtra = $extra;
            return cookieArrayToString($jar);
        }
        $lastErr = extractLoginErrorSnippet($body);
    }

    $diag = [
        'url' => $lastUrl,
        'form' => $formFound ? 'yes' : 'no',
        'fields' => implode(',', $lastFieldNames),
        'selects' => implode(',', array_keys($selectOptions)),
        'batch_tried' => implode(',', array_unique($triedBatches)),
        'err' => $lastErr !== '' ? $lastErr : '(none)',
    ];
    error_log('PBSCERP login failed: url=' . $diag['url']
        . ' form=' . $diag['form']
        . ' fields=[' . $diag['fields'] . ']'
        . ' selects=[' . $diag['selects'] . ']'
        . ' batch_tried=[' . $diag['batch_tried'] . ']'
        . ' err=' . $diag['err']);

    if (!$formFound) {
        throw new Exception('ERP login failed: no HTML login form found at LOGIN_URL.');
    }
    if (stripos($lastErr, 'captcha') !== false) {
        throw new Exception('ERP login failed: captcha required on login page.');
    }
    if (stripos($lastErr, 'batch') !== false && stripos($lastErr, 'invalid credentials') === false) {
        throw new Exception('ERP login failed: batch mismatch.');
    }
    throw new Exception('ERP login failed. Please check your password and try again.');
}

// Looks up the current student's saved password and logs in again.
// Returns the new cookie string, or null if there's nothing to retry with.
function tryAutoRelogin() {
    $hash = basename(botDir());
    $file = userFile($hash);
    if (!is_file($file)) return null;
    $u = readJson($file);
    if (empty($u['password_enc']) || empty($u['roll'])) return null;
    try {
        $password = decryptCookie($u['password_enc']); // same AES-GCM helper works for any string
        $usedRoll = null;
        $usedPassword = null;
        $usedExtra = null;
        $savedExtra = is_array($u['login_extra'] ?? null) ? $u['login_extra'] : [];
        $cookie = erpLogin($u['roll'], $password, $u['login_roll'] ?? $u['roll'], $usedRoll, $usedPassword, $savedExtra, $usedExtra);
        if (($usedRoll !== null && ($u['login_roll'] ?? '') !== $usedRoll)
            || ($usedPassword !== null && $usedPassword !== $password)
            || (is_array($usedExtra) && $usedExtra !== $savedExtra)) {
            $encPwd = $usedPassword !== null ? encryptCookie($usedPassword) : $u['password_enc'];
            updateJson($file, function (array &$rec) use ($usedRoll, $encPwd, $usedExtra) {
                if ($usedRoll !== null) $rec['login_roll'] = $usedRoll;
                $rec['password_enc'] = $encPwd;
                if (is_array($usedExtra)) $rec['login_extra'] = $usedExtra;
            });
        }
        return $cookie;
    } catch (Throwable $e) {
        logBotError('auto re-login', $e);
        return null;
    }
}

// Saves the current session cookie for the current student, so a refreshed/renewed
// cookie is remembered the same way the original registration cookie was.
function saveCurrentCookie($cookie) {
    $hash = basename(botDir());
    $file = userFile($hash);
    if (!is_file($file)) return;
    $enc = encryptCookie($cookie);
    updateJson($file, function (array &$u) use ($enc) { $u['cookie_enc'] = $enc; });
}

// ---------- drawing ----------
function fontFile($bold = false) {
    static $found = [];
    $key = (int)$bold;
    if (isset($found[$key])) return $found[$key];
    $b = $bold ? '-Bold' : '';
    foreach ([__DIR__ . "/font$b.ttf", "/usr/share/fonts/truetype/dejavu/DejaVuSans$b.ttf",
              '/usr/share/fonts/truetype/liberation/LiberationSans-' . ($bold ? 'Bold' : 'Regular') . '.ttf'] as $f)
        if (@is_readable($f)) return $found[$key] = $f;
    return $bold ? fontFile() : null;
}
function canDraw() { return function_exists('imagettftext') && fontFile(); }

function color($im, $hex) { return imagecolorallocate($im, ...sscanf($hex, '#%02x%02x%02x')); }
function canvas($w, $h, $bg) {
    $im = imagecreatetruecolor($w * S, $h * S);
    imagefill($im, 0, 0, color($im, $bg));
    return $im;
}
function box($im, $x1, $y1, $x2, $y2, $hex, $r = 0) {
    $c = color($im, $hex);
    $x1 = (int)round($x1 * S);
    $y1 = (int)round($y1 * S);
    $x2 = (int)round($x2 * S);
    $y2 = (int)round($y2 * S);
    $r = (int)round($r * S);
    imagefilledrectangle($im, $x1 + $r, $y1, $x2 - $r, $y2, $c);
    imagefilledrectangle($im, $x1, $y1 + $r, $x2, $y2 - $r, $c);
    if ($r > 0) foreach ([[$x1 + $r, $y1 + $r], [$x2 - $r, $y1 + $r], [$x1 + $r, $y2 - $r], [$x2 - $r, $y2 - $r]] as [$cx, $cy])
        imagefilledellipse($im, (int)$cx, (int)$cy, 2 * $r, 2 * $r, $c);
}
// Width of text in layout pixels
function width($s, $size, $bold = false) {
    $b = imagettfbbox($size * 0.75, 0, fontFile($bold), $s);
    return $b[2] - $b[0];
}
// $y is the vertical middle. $align: l, m or r
function text($im, $x, $y, $s, $size, $hex, $bold = false, $align = 'l') {
    if ($align !== 'l') $x -= width($s, $size, $bold) / ($align === 'm' ? 2 : 1);
    imagettftext($im, $size * 0.75 * S, 0, (int)($x * S), (int)(($y + $size * 0.36) * S), color($im, $hex), fontFile($bold), $s);
}
function studentTargetFile($dir = null) {
    return ($dir !== null ? $dir : botDir()) . '/target.json';
}
function formatTargetPct($pct) {
    $v = round((float)$pct, 1);
    return (abs($v - round($v)) < 0.05) ? (string)(int)round($v) : number_format($v, 1);
}
function getStudentTarget($dir = null) {
    $data = readJson(studentTargetFile($dir));
    if (isset($data['target_percent']) && is_numeric($data['target_percent'])) {
        $t = round((float)$data['target_percent'], 1);
        if ($t >= 76 && $t <= 100) return $t;
    }
    return (float)MIN_PERCENT;
}
function saveStudentTarget($percent, $dir = null) {
    $file = studentTargetFile($dir);
    $t = round((float)$percent, 1);
    if ($t <= MIN_PERCENT) {
        @unlink($file);
        return (float)MIN_PERCENT;
    }
    updateJson($file, function (array &$data) use ($t) {
        $prev = isset($data['target_percent']) ? round((float)$data['target_percent'], 1) : null;
        $data['target_percent'] = $t;
        $data['updated_at'] = date('c');
        if ($prev !== $t) {
            $data['is_below'] = false;
            unset($data['first_alert_date'], $data['last_alert_date'], $data['last_alert_at'], $data['recovered_at']);
        }
    });
    return $t;
}
function studentMonitoringFile($dir = null) {
    return ($dir !== null ? $dir : botDir()) . '/monitoring.json';
}
function isStudentMonitoringEnabled($dir = null) {
    $file = studentMonitoringFile($dir);
    if (!is_file($file)) return true;
    $data = readJson($file);
    return !array_key_exists('enabled', $data) || (bool)$data['enabled'];
}
function setStudentMonitoringEnabled($enabled, $dir = null) {
    $flag = (bool)$enabled;
    if (isStudentMonitoringEnabled($dir) === $flag && is_file(studentMonitoringFile($dir))) {
        return $flag;
    }
    updateJson(studentMonitoringFile($dir), function (array &$data) use ($flag) {
        $data['enabled'] = $flag;
        $data['updated_at'] = date('c');
    });
    return $flag;
}
function isGlobalMonitoringEnabled() {
    $meta = readJson(adminMetaFile());
    return !array_key_exists('monitoring_enabled', $meta) || (bool)$meta['monitoring_enabled'];
}
function setGlobalMonitoringEnabled($enabled) {
    $flag = (bool)$enabled;
    $meta = readJson(adminMetaFile());
    if (array_key_exists('monitoring_enabled', $meta) && (bool)$meta['monitoring_enabled'] === $flag) {
        return $flag;
    }
    updateJson(adminMetaFile(), function (array &$meta) use ($flag) {
        $meta['monitoring_enabled'] = $flag;
        $meta['monitoring_updated_at'] = date('c');
    });
    return $flag;
}
function formatDurationHuman($seconds) {
    $sec = max(0, (int)$seconds);
    if ($sec < 60) return $sec . 's';
    $days = intdiv($sec, 86400);
    $sec %= 86400;
    $hours = intdiv($sec, 3600);
    $sec %= 3600;
    $mins = intdiv($sec, 60);
    $parts = [];
    if ($days > 0) $parts[] = $days . 'd';
    if ($hours > 0) $parts[] = $hours . 'h';
    if ($mins > 0 && $days === 0) $parts[] = $mins . 'm';
    return $parts ? implode(' ', $parts) : '1m';
}
function parseBotPauseDuration($raw) {
    $s = strtolower(trim((string)$raw));
    if ($s === '') return null;
    $total = 0;
    if (preg_match('/^\d+$/', $s)) {
        $total = ((int)$s) * 60;
    } elseif (preg_match('/^(?:(\d+)\s*(?:d|days?))?\s*(?:(\d+)\s*(?:h|hr|hrs|hours?))?\s*(?:(\d+)\s*(?:m|min|mins|minutes?))?\s*(?:(\d+)\s*(?:s|sec|secs|seconds?))?$/i', $s, $m)) {
        $d = (int)($m[1] ?? 0);
        $h = (int)($m[2] ?? 0);
        $min = (int)($m[3] ?? 0);
        $sec = (int)($m[4] ?? 0);
        $total = $d * 86400 + $h * 3600 + $min * 60 + $sec;
    } else {
        return null;
    }
    if ($total < 10) return null;
    return min($total, 30 * 86400); // cap timed pause at 30 days
}
function parseBotPauseArgs($rawArg) {
    $raw = trim((string)$rawArg);
    if ($raw === '') return ['duration_sec' => null, 'reason' => ''];
    $clean = stripCmdBrackets($raw);
    if (preg_match('/^((?:\d+\s*(?:d|days?|h|hr|hrs|hours?|m|min|mins|minutes?|s|sec|secs|seconds?)\s*)+)(?:\s+(.*))?$/i', $clean, $m)) {
        $dur = parseBotPauseDuration(trim($m[1]));
        if ($dur !== null) {
            return ['duration_sec' => $dur, 'reason' => trim((string)($m[2] ?? ''))];
        }
    }
    $parts = preg_split('/\s+/', $clean, 2);
    $firstDur = parseBotPauseDuration($parts[0] ?? '');
    if ($firstDur !== null) {
        return ['duration_sec' => $firstDur, 'reason' => trim((string)($parts[1] ?? ''))];
    }
    return ['duration_sec' => null, 'reason' => $clean];
}
function getBotState() {
    $metaFile = adminMetaFile();
    $meta = readJson($metaFile);
    $mode = strtolower(trim((string)($meta['bot_state'] ?? 'running')));
    if (!in_array($mode, ['running', 'paused', 'stopped'], true)) {
        $mode = 'running';
    }
    $until = isset($meta['bot_pause_until']) && is_numeric($meta['bot_pause_until'])
        ? (int)$meta['bot_pause_until']
        : null;
    $reason = trim((string)($meta['bot_pause_reason'] ?? ''));
    $updatedAt = $meta['bot_state_updated_at'] ?? null;
    $updatedBy = $meta['bot_state_updated_by'] ?? null;
    $autoResumed = false;

    if ($mode === 'paused' && $until !== null && time() >= $until) {
        $autoResumed = true;
        $mode = 'running';
        $until = null;
        $reason = '';
        $updatedAt = date('c');
        $updatedBy = 'auto_resume';
        updateJson($metaFile, function (array &$m) use ($updatedAt) {
            if (($m['bot_state'] ?? '') === 'paused' && isset($m['bot_pause_until']) && time() >= (int)$m['bot_pause_until']) {
                $m['bot_state'] = 'running';
                $m['bot_pause_until'] = null;
                $m['bot_pause_reason'] = '';
                $m['bot_state_updated_at'] = $updatedAt;
                $m['bot_state_updated_by'] = 'auto_resume';
            }
        });
    }

    $remaining = ($mode === 'paused' && $until !== null) ? max(0, $until - time()) : null;
    return [
        'mode' => $mode,
        'is_running' => ($mode === 'running'),
        'until' => $until,
        'remaining_sec' => $remaining,
        'reason' => $reason,
        'updated_at' => $updatedAt,
        'updated_by' => $updatedBy,
        'auto_resumed' => $autoResumed,
    ];
}
function setBotState($mode, $durationSec = null, $reason = '', $actor = 'admin') {
    $norm = strtolower(trim((string)$mode));
    if (!in_array($norm, ['running', 'paused', 'stopped'], true)) {
        $norm = 'running';
    }
    $cleanReason = trim((string)$reason);
    if (function_exists('mb_substr')) {
        $cleanReason = mb_substr($cleanReason, 0, 240, 'UTF-8');
    } else {
        $cleanReason = substr($cleanReason, 0, 240);
    }
    $until = ($norm === 'paused' && $durationSec !== null && (int)$durationSec > 0)
        ? (time() + (int)$durationSec)
        : null;
    if ($norm === 'running') {
        $until = null;
        $cleanReason = '';
    }
    $nowIso = date('c');
    $actorStr = trim((string)$actor) !== '' ? trim((string)$actor) : 'admin';
    updateJson(adminMetaFile(), function (array &$meta) use ($norm, $until, $cleanReason, $nowIso, $actorStr) {
        $meta['bot_state'] = $norm;
        $meta['bot_pause_until'] = $until;
        $meta['bot_pause_reason'] = $cleanReason;
        $meta['bot_state_updated_at'] = $nowIso;
        $meta['bot_state_updated_by'] = $actorStr;
    });
    return getBotState();
}
function isBotOperational() {
    return getBotState()['mode'] === 'running';
}
function formatBotStateSummaryLine(array $state) {
    $mode = $state['mode'] ?? 'running';
    if ($mode === 'stopped') {
        return 'STOPPED' . (!empty($state['reason']) ? ' (' . $state['reason'] . ')' : '');
    }
    if ($mode === 'paused') {
        if (!empty($state['until'])) {
            $istDt = (new DateTime('@' . (int)$state['until']))->setTimezone(new DateTimeZone('Asia/Kolkata'));
            $left = formatDurationHuman((int)($state['remaining_sec'] ?? 0));
            $base = 'PAUSED until ' . $istDt->format('d M, h:i A') . " IST ($left left)";
        } else {
            $base = 'PAUSED (until resumed)';
        }
        return !empty($state['reason']) ? "$base — {$state['reason']}" : $base;
    }
    return 'RUNNING';
}
function formatBotStateMessageForUser(array $state) {
    $mode = $state['mode'] ?? 'running';
    $reasonLine = !empty($state['reason']) ? "\nReason: {$state['reason']}" : '';
    if ($mode === 'stopped') {
        return "🛑 The bot is currently stopped by the administrator.$reasonLine\nPlease check back later.";
    }
    if (!empty($state['until'])) {
        $left = formatDurationHuman((int)($state['remaining_sec'] ?? 0));
        $istDt = (new DateTime('@' . (int)$state['until']))->setTimezone(new DateTimeZone('Asia/Kolkata'));
        return "⏸ The bot is temporarily paused for maintenance.$reasonLine\nExpected back around {$istDt->format('h:i A')} IST (~$left).\nPlease try again shortly.";
    }
    return "⏸ The bot is temporarily paused by the administrator.$reasonLine\nPlease try again shortly.";
}
function formatBotStateAdminReply(array $state) {
    $line = formatBotStateSummaryLine($state);
    if ($state['mode'] === 'paused') {
        return "⏸ Bot status: $line\n\nAll non-admin commands and automatic alerts are paused.\n• Send /admin resume (or /resume) anytime to bring the bot back online.";
    }
    if ($state['mode'] === 'stopped') {
        return "🛑 Bot status: $line\n\nThe bot has stopped replying to users and paused all background alerts.\n• Send /admin resume (or /resume) when you are ready to restart.";
    }
    return "▶️ Bot status: $line\n\nUsers can run commands normally and background alerts are active.\n• /admin pause [30m|2h|1d] [reason]\n• /admin stop [reason]";
}
function countMutedStudents() {
    $muted = 0;
    foreach (groupedChatUsers() as $hash => $chats) {
        if (!$chats) continue;
        if (!isStudentMonitoringEnabled(studentDir($hash))) $muted++;
    }
    return $muted;
}
function classesNeededCount($a, $h, $target = null) {
    $t = ($target === null) ? getStudentTarget() : (float)$target;
    if ($t >= 100) {
        if ($h <= 0 || $a >= $h) return 0;
        return max(0, (int)ceil(round((99.0 * $h - 100 * $a) / (100 - 99.0), 6)));
    }
    if ($t <= 0 || $h <= 0 || ($a * 100 / $h) >= $t) return 0;
    return max(0, (int)ceil(round(($t * $h - 100 * $a) / (100 - $t), 6)));
}
function level($p, $target = null) {
    $t = ($target === null) ? getStudentTarget() : (float)$target;
    $warn = max(65.0, $t - 10.0);
    return $p >= $t ? '#10b981' : ($p >= $warn ? '#f59e0b' : '#ef4444');
}
function need($a, $h, $target = null) {
    $t = ($target === null) ? getStudentTarget() : (float)$target;
    $tLabel = formatTargetPct($t);
    if ($t >= 100 && $h > 0 && $a < $h) {
        $n99 = classesNeededCount($a, $h, 99.0);
        return "100% unreachable after absence; attend next $n99 classes for 99%";
    }
    $n = classesNeededCount($a, $h, $t);
    return $n > 0 ? "Attend next $n classes to reach {$tLabel}%" : "You are at or above {$tLabel}%";
}
function ring($im, $x, $y, $r, $w, $p, $size, $overrideColor = null) {
    $k = 3; $d = 2 * $r * S * $k; $c = (int)($d / 2); // drawn big, then shrunk to smooth edges
    $t = imagecreatetruecolor($d, $d);
    imagefill($t, 0, 0, color($t, '#ffffff'));
    imagefilledellipse($t, $c, $c, $d, $d, color($t, '#e4e5f2'));
    $arcColor = ($overrideColor !== null && $overrideColor !== '') ? $overrideColor : level($p);
    $sweep = (int)round(min(100, $p) * 3.6);
    if ($sweep >= 360) imagefilledellipse($t, $c, $c, $d, $d, color($t, $arcColor));
    elseif ($sweep > 0) imagefilledarc($t, $c, $c, $d, $d, 270, 270 + $sweep, color($t, $arcColor), IMG_ARC_PIE);
    imagefilledellipse($t, $c, $c, $d - 2 * $w * S * $k, $d - 2 * $w * S * $k, color($t, '#ffffff'));
    imagecopyresampled($im, $t, ($x - $r) * S, ($y - $r) * S, 0, 0, 2 * $r * S, 2 * $r * S, $d, $d);
    text($im, $x, $y, round($p, 0, PHP_ROUND_HALF_EVEN) . '%', $size, '#0f2547', true, 'm');
}

function sendImage($im) {
    $chats = activeChats();
    if (!$chats) return;
    $dir = botDir();
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    // Unique temp filename prevents concurrent webhook requests from overwriting each other's image.
    $file = $dir . '/table_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.png';
    $sent = 0;
    $lastError = null;
    try {
        imagepng($im, $file, 1); // low compression = faster
        foreach ($chats as $chat) {
            try {
                $res = tg('sendPhoto', ['chat_id' => $chat, 'photo' => new CURLFile($file, 'image/png', 'table.png')], true);
                if (empty($res['ok'])) throw new Exception('Telegram refused the image.');
                $sent++;
            } catch (Throwable $e) {
                $lastError = $e;
                error_log("PBSCERP Telegram sendPhoto failed for chat $chat: " . $e->getMessage());
            }
        }
    } finally {
        if (is_file($file)) @unlink($file);
    }
    if ($sent === 0 && $lastError) throw $lastError;
    if ($sent === 0) throw new Exception('Telegram refused the image.');
}

function isTotal(array $r) { return in_array('Total', $r, true) || isSummaryTotalRow($r); }
function nameCol(array $t) {
    $i = find($t['cols'], '/subject|course|name|title|paper/i', '/code|held|attend|present|absent/i');
    if ($i !== null) return $i;
    foreach ($t['rows'][0] as $i => $v) if ($v !== '' && !is_numeric($v)) return $i;
    return 0;
}
// Subject, held, attended, absent and % for one row
function stats(array $t, array $r) {
    $hCol = heldCol($t['cols']);
    $aCol = attCol($t['cols']);
    $abCol = find($t['cols'], '/absent/i', '/%|percent/i');
    [$h, $a] = parseAttPair($r[$hCol] ?? '', $r[$aCol] ?? '', $abCol !== null ? ($r[$abCol] ?? null) : null);
    return ['name' => $r[nameCol($t)], 'h' => $h, 'a' => $a, 'ab' => max(0, $h - $a), 'p' => $h > 0 ? $a * 100 / $h : 0];
}

// Ring dashboard
function sendRings(array $t) {
    $subjects = []; $total = null;
    foreach ($t['rows'] as $r) {
        if (isTotal($r)) $total = stats($t, $r);
        else $subjects[] = stats($t, $r);
    }
    foreach ([$subjects] as $part) {
        $im = canvas(900, 300 + (int)ceil(count($part) / 2) * 190, '#f3f3fb');
        box($im, 30, 30, 870, 280, '#ffffff', 24);
        ring($im, 170, 155, 100, 24, $total['p'], 42);
        text($im, 320, 115, 'Overall Attendance', 34, '#1f2140', true);
        text($im, 320, 165, "{$total['a']} attended out of {$total['h']}", 24, '#6b6f8e');
        text($im, 320, 208, need($total['a'], $total['h']), 22, level($total['p']), true);
        foreach ($part as $i => $s) {
            $x = 30 + ($i % 2) * 430; $y = 300 + intdiv($i, 2) * 190;
            box($im, $x, $y, $x + 411, $y + 170, '#ffffff', 22);
            ring($im, $x + 85, $y + 85, 58, 14, $s['p'], 24);
            if (!$s['h']) { box($im, $x + 52, $y + 68, $x + 118, $y + 102, '#ffffff'); text($im, $x + 85, $y + 85, '-', 24, '#1f2140', true, 'm'); }
            foreach (array_slice(fit($s['name'], 232, 18), 0, 4) as $j => $l) text($im, $x + 165, $y + 30 + $j * 27, $l, 18, '#1f2140', true);
            text($im, $x + 165, $y + 146, $s['h'] ? "{$s['a']} / {$s['h']} classes" : 'No classes yet', 17, '#6b6f8e');
        }
        sendImage($im);
    }
}

// Report card. A cell is ['v'=>text, 'was'=>old text or null, 'c'=>colour]
function sendCard($title, $sub, array $heads, array $rows, ?array $total = null, $perPage = 15) {
    $perPage = max(1, (int)$perPage);
    $chunks = array_chunk($rows, $perPage);
    foreach ($chunks as $n => $part) {
        $widths = []; $lines = [];
        foreach (array_merge([$heads], array_map(function ($r) { return array_column($r, 'v'); }, $part)) as $r)
            foreach ($r as $i => $v) {
                $l = explode("\n", wordwrap($v, 28, "\n", true));
                foreach ($l as $one) $widths[$i] = max($widths[$i] ?? 60, width($one, 22, true));
            }
        foreach ($part as $r)
            foreach ($r as $i => $c) if ($c['was'] !== null) $widths[$i] = max($widths[$i], width('was ' . $c['was'], 16));
        $count = count($widths);
        $W = (int)max(900, array_sum($widths) + 28 * $count + 80, width($title, 34, true) + 80, width($sub, 18) + 80);
        $gap = ($W - 80 - array_sum($widths)) / max(1, $count - 1);
        // Extra space goes after the first column so numbers stay together on the right
        if ($gap > 60) { $widths[0] += ($gap - 60) * ($count - 1); $gap = 60; }
        foreach ($part as $r) {
            $h = 76;
            foreach ($r as $c) $h = max($h, count(explode("\n", wordwrap($c['v'], 28, "\n", true))) * 28 + ($c['was'] !== null ? 50 : 30));
            $lines[] = $h;
        }
        $last = $total && $n === count($chunks) - 1;
        $H = 200 + array_sum($lines) + ($last ? 140 : 30);
        $im = canvas($W, $H, '#faf6ee');
        box($im, 0, 0, $W, 130, '#1e3a5f');
        text($im, 40, 48, $title, 34, '#ffffff', true);
        text($im, 40, 95, $sub, 18, '#b8c7dc');
        $xs = []; $x = 40;
        foreach ($widths as $i => $w) { $xs[$i] = $i === 0 ? $x : $x + $w / 2; $x += $w + $gap; }
        foreach ($heads as $i => $h) text($im, $xs[$i], 167, $h, 19, '#1e3a5f', true, $i ? 'm' : 'l');
        box($im, 30, 188, $W - 30, 191, '#1e3a5f');
        $y = 200;
        foreach ($part as $k => $r) {
            if ($k % 2 === 0) box($im, 30, $y, $W - 30, $y + $lines[$k], '#f1e9da');
            foreach ($r as $i => $c) {
                $l = explode("\n", wordwrap($c['v'], 28, "\n", true));
                $mid = $y + $lines[$k] / 2 - ($c['was'] !== null ? 12 : 0) - (count($l) - 1) * 14;
                foreach ($l as $j => $one) text($im, $xs[$i], $mid + $j * 28, $one, 21, $c['c'], $i > 0, $i ? 'm' : 'l');
                if ($c['was'] !== null) {
                    $wasColor = attendanceStatusColor($c['was'], '#77716a');
                    text($im, $xs[$i], $y + $lines[$k] - 20, 'was ' . $c['was'], 16, $wasColor, false, $i ? 'm' : 'l');
                }
            }
            $y += $lines[$k];
        }
        if ($last) {
            box($im, 30, $y + 10, $W - 30, $y + 110, '#1e3a5f');
            box($im, 33, $y + 13, $W - 33, $y + 107, '#faf6ee');
            text($im, 55, $y + 47, $total['left'], 28, '#1f2140', true);
            text($im, 55, $y + 84, $total['note'], 18, '#1f2140');
            text($im, $W - 55, $y + 60, $total['right'], 40, $total['c'], true, 'r');
        }
        sendImage($im);
    }
}

function attendanceStatusColor($value, $fallback = '#1f2140') {
    $colors = [
        'good' => '#16a34a',
        'pass' => '#16a34a',
        'present' => '#16a34a',
        'p' => '#16a34a',
        'needs improvement' => '#dc2626',
        'fail' => '#dc2626',
        'absent' => '#dc2626',
        'a' => '#dc2626',
        'ab' => '#dc2626',
    ];
    $raw = (string)$value;
    $key = strtolower(trim($raw));
    if (isset($colors[$key])) return $colors[$key];
    if (preg_match('/\b(absent|ab)\b/i', $raw)) return '#dc2626';
    if (preg_match('/\bpresent\b/i', $raw)) return '#16a34a';
    return $fallback;
}

function cell($v, $was = null) {
    $str = (string)$v;
    return ['v' => $str, 'was' => $was === null ? null : (string)$was, 'c' => attendanceStatusColor($str, '#1f2140')];
}

// Plain messages, used when GD or a font is missing
function sendText($title, $cols, $rows) {
    $text = "$title\n";
    foreach ($rows as $r) {
        $text .= "\n";
        foreach ($r as $i => $v) if ($v !== '') $text .= ($cols[$i] !== '' ? $cols[$i] . ': ' : '') . "$v\n";
        if (strlen($text) > 3000) { say($text); $text = ''; }
    }
    if ($text !== '') say($text);
}

function isAttendance(array $t) { return heldCol($t['cols']) !== null && attCol($t['cols']) !== null; }

// Convert common ERP date formats to YYYY-MM-DD without guessing ambiguous missing dates.
function attendanceDateIso($value) {
    $value = trim((string)$value);
    if ($value === '') return null;
    $formats = ['!Y-m-d', '!d-m-Y', '!d/m/Y', '!m/d/Y', '!d.m.Y', '!d M Y', '!d F Y', '!Y/m/d'];
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $value, new DateTimeZone('Asia/Kolkata'));
        $errors = DateTime::getLastErrors();
        if ($dt && ($errors === false || (!$errors['warning_count'] && !$errors['error_count'])))
            return $dt->format('Y-m-d');
    }
    $ts = strtotime($value);
    return $ts === false ? null : date('Y-m-d', $ts);
}

// Normalizes an ERP period label (e.g. "P1", "Period 2", "H3") to "P1", "P2", etc.
function normalizePeriodLabel($label) {
    $t = trim((string)$label);
    if (preg_match('/^(?:p|period|hr|hour|h)\s*(\d{1,2})\b/i', $t, $m)) return 'P' . (int)$m[1];
    if (preg_match('/^(\d{1,2})$/', $t, $m)) return 'P' . (int)$m[1];
    return strtoupper(preg_replace('/\s+/', '', $t));
}

// Normalizes a period cell value into Present / Absent (or null if unposted/empty).
function normalizePeriodStatus($value) {
    $v = trim((string)$value);
    if ($v === '' || $v === '-' || strcasecmp($v, 'n/a') === 0 || strcasecmp($v, 'na') === 0) return null;
    if (preg_match('/\b(absent|ab)\b|^\s*a\s*$|^\s*0\s*$/i', $v)) return 'Absent';
    if (preg_match('/\b(present|pr|attended|od)\b|^\s*p\s*$|^\s*1\s*$/i', $v)) return 'Present';
    return null;
}

// Renders a card with explicit period-by-period declaration tags (e.g. "P1 Present", "P2 Absent").
function sendPeriodTagCard($title, $sub, array $tagGroups, array $heads = [], array $rows = [], ?array $total = null) {
    if (!canDraw()) {
        $text = "$title\n$sub\n";
        foreach ($tagGroups as $group) {
            if (!empty($group['label'])) $text .= "\n{$group['label']}: ";
            $labels = array_map(function ($tag) { return $tag['period'] . ' ' . $tag['status']; }, $group['tags']);
            $text .= implode(' · ', $labels) . "\n";
        }
        if ($rows) {
            foreach ($rows as $r) {
                $parts = [];
                foreach ($r as $i => $c) $parts[] = (($heads[$i] ?? '') !== '' ? $heads[$i] . ': ' : '') . $c['v'];
                $text .= "\n" . implode(' | ', $parts);
            }
        }
        if ($total) $text .= "\n\n{$total['left']} ({$total['right']}) - {$total['note']}";
        say(trim($text));
        return;
    }

    $widths = []; $lines = [];
    if ($heads && $rows) {
        foreach (array_merge([$heads], array_map(function ($r) { return array_column($r, 'v'); }, $rows)) as $r) {
            foreach ($r as $i => $v) {
                foreach (explode("\n", wordwrap((string)$v, 28, "\n", true)) as $one) {
                    $widths[$i] = max($widths[$i] ?? 60, width($one, 20, true));
                }
            }
        }
        foreach ($rows as $r) {
            foreach ($r as $i => $c) {
                if ($c['was'] !== null) $widths[$i] = max($widths[$i], width('was ' . $c['was'], 15));
            }
        }
    }
    $count = count($widths);
    $tableW = $count ? (array_sum($widths) + 28 * $count + 80) : 0;
    $W = (int)max(900, $tableW, width($title, 34, true) + 80, width($sub, 18) + 80);

    // Pre-layout period tag rows so canvas height is exact
    $tagLayouts = [];
    $tagBlockH = 0;
    $maxTagX = $W - 40;
    foreach ($tagGroups as $group) {
        $tags = $group['tags'] ?? [];
        if (!$tags) continue;
        $curX = 40;
        $curRow = 0;
        $placed = [];
        foreach ($tags as $tag) {
            $label = $tag['period'] . ' ' . $tag['status'];
            $tw = (int)ceil(width($label, 18, true)) + 34;
            if ($curX > 40 && $curX + $tw > $maxTagX) {
                $curX = 40;
                $curRow++;
            }
            $placed[] = ['label' => $label, 'status' => $tag['status'], 'x' => $curX, 'row' => $curRow, 'w' => $tw];
            $curX += $tw + 12;
        }
        $rowsCount = $curRow + 1;
        $hasLabel = !empty($group['label']);
        $gh = ($hasLabel ? 34 : 0) + $rowsCount * 46 + 16;
        $tagLayouts[] = ['label' => $group['label'] ?? '', 'placed' => $placed, 'h' => $gh];
        $tagBlockH += $gh;
    }

    $gap = 0; $xs = [];
    if ($count) {
        $gap = ($W - 80 - array_sum($widths)) / max(1, $count - 1);
        if ($gap > 60) { $widths[0] += ($gap - 60) * ($count - 1); $gap = 60; }
        $x = 40;
        foreach ($widths as $i => $w) { $xs[$i] = $i === 0 ? $x : $x + $w / 2; $x += $w + $gap; }
        foreach ($rows as $r) {
            $h = 72;
            foreach ($r as $c) $h = max($h, count(explode("\n", wordwrap($c['v'], 28, "\n", true))) * 26 + ($c['was'] !== null ? 46 : 26));
            $lines[] = $h;
        }
    }

    $hasTable = ($count > 0 && count($rows) > 0);
    $H = 156 + $tagBlockH + ($hasTable ? 56 + array_sum($lines) : 0) + ($total ? 130 : 26);
    $im = canvas($W, $H, '#faf6ee');
    box($im, 0, 0, $W, 128, '#1e3a5f');
    text($im, 40, 48, $title, 34, '#ffffff', true);
    text($im, 40, 94, $sub, 18, '#b8c7dc');

    $y = 152;
    foreach ($tagLayouts as $grp) {
        if ($grp['label'] !== '') {
            text($im, 40, $y + 12, $grp['label'], 17, '#475569', true);
            $y += 34;
        }
        foreach ($grp['placed'] as $p) {
            $isPresent = ($p['status'] === 'Present');
            $bg = $isPresent ? '#dcfce7' : '#fee2e2';
            $border = $isPresent ? '#16a34a' : '#dc2626';
            $fg = $isPresent ? '#15803d' : '#b91c1c';
            $ty = $y + $p['row'] * 46;
            box($im, $p['x'], $ty, $p['x'] + $p['w'], $ty + 36, $border, 8);
            box($im, $p['x'] + 2, $ty + 2, $p['x'] + $p['w'] - 2, $ty + 34, $bg, 6);
            text($im, $p['x'] + $p['w'] / 2, $ty + 18, $p['label'], 18, $fg, true, 'm');
        }
        $y += $grp['h'] - ($grp['label'] !== '' ? 34 : 0);
    }

    if ($hasTable) {
        foreach ($heads as $i => $h) text($im, $xs[$i], $y + 20, $h, 18, '#1e3a5f', true, $i ? 'm' : 'l');
        box($im, 30, $y + 40, $W - 30, $y + 43, '#1e3a5f');
        $y += 50;
        foreach ($rows as $k => $r) {
            if ($k % 2 === 0) box($im, 30, $y, $W - 30, $y + $lines[$k], '#f1e9da');
            foreach ($r as $i => $c) {
                $l = explode("\n", wordwrap($c['v'], 28, "\n", true));
                $mid = $y + $lines[$k] / 2 - ($c['was'] !== null ? 11 : 0) - (count($l) - 1) * 13;
                foreach ($l as $j => $one) text($im, $xs[$i], $mid + $j * 26, $one, 20, $c['c'], $i > 0, $i ? 'm' : 'l');
                if ($c['was'] !== null) {
                    $wasColor = attendanceStatusColor($c['was'], '#77716a');
                    text($im, $xs[$i], $y + $lines[$k] - 18, 'was ' . $c['was'], 15, $wasColor, false, $i ? 'm' : 'l');
                }
            }
            $y += $lines[$k];
        }
    }

    if ($total) {
        box($im, 30, $y + 12, $W - 30, $y + 108, '#1e3a5f');
        box($im, 33, $y + 15, $W - 33, $y + 105, '#faf6ee');
        text($im, 55, $y + 46, $total['left'], 27, '#1f2140', true);
        text($im, 55, $y + 82, $total['note'], 17, '#1f2140');
        text($im, $W - 55, $y + 59, $total['right'], 38, $total['c'], true, 'r');
    }
    sendImage($im);
}

// Extracts period-by-period tags (e.g. P1 Present, P2 Absent) from date-wise tables.
function extractTodayPeriodData(array $tables, $targetIso = null) {
    if ($targetIso === null) {
        $targetIso = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }
    $foundDateColumn = false;
    foreach ($tables as $t) {
        $dateCol = find($t['cols'], '/(^|\b)(date|attendance date|day)(\b|$)/i');
        if ($dateCol === null) continue;
        $foundDateColumn = true;
        $matching = [];
        foreach ($t['rows'] as $r) {
            $iso = attendanceDateIso($r[$dateCol] ?? '');
            if ($iso === $targetIso && !isTotal($r)) $matching[] = $r;
        }
        if (!$matching) continue;

        $periodCols = [];
        foreach ($t['cols'] as $i => $head) {
            if (preg_match('/^\s*(?:p|period|hr|hour|h)\s*\d+\s*$/i', $head)) $periodCols[] = $i;
        }

        $tags = [];
        if ($periodCols) {
            foreach ($matching as $r) {
                foreach ($periodCols as $i) {
                    $st = normalizePeriodStatus($r[$i] ?? '');
                    if ($st === null) continue;
                    $tags[] = [
                        'period' => normalizePeriodLabel($t['cols'][$i]),
                        'status' => $st,
                        'raw' => trim((string)($r[$i] ?? '')),
                    ];
                }
            }
        } else {
            // Vertical layout fallback: Date | Period | Subject | Status
            $pCol = find($t['cols'], '/period|hour|slot/i');
            $sCol = find($t['cols'], '/status|attendance|present|absent|remarks/i');
            foreach ($matching as $idx => $r) {
                $pLabel = $pCol !== null && trim((string)($r[$pCol] ?? '')) !== ''
                    ? normalizePeriodLabel($r[$pCol])
                    : 'P' . ($idx + 1);
                $st = $sCol !== null ? normalizePeriodStatus($r[$sCol] ?? '') : null;
                if ($st === null) continue;
                $tags[] = [
                    'period' => $pLabel,
                    'status' => $st,
                    'raw' => trim((string)($r[$sCol] ?? '')),
                ];
            }
        }

        return [
            'found_date_column' => true,
            'has_entries' => true,
            'date_iso' => $targetIso,
            'date_label' => date('d M Y', strtotime($targetIso)),
            'tags' => $tags,
            'cols' => $t['cols'],
            'rows' => $matching,
        ];
    }
    return [
        'found_date_column' => $foundDateColumn,
        'has_entries' => false,
        'date_iso' => $targetIso,
        'date_label' => date('d M Y', strtotime($targetIso)),
        'tags' => [],
        'cols' => [],
        'rows' => [],
    ];
}

// Extracts changed or newly posted period tags by comparing new vs previous date-wise tables.
function extractChangedPeriodGroups(array $newTables, array $oldTables) {
    $oldMap = [];
    foreach ($oldTables as $t) {
        $dateCol = find($t['cols'], '/(^|\b)(date|attendance date|day)(\b|$)/i');
        if ($dateCol === null) continue;
        $periodCols = [];
        foreach ($t['cols'] as $i => $head) {
            if (preg_match('/^\s*(?:p|period|hr|hour|h)\s*\d+\s*$/i', $head)) $periodCols[$i] = normalizePeriodLabel($head);
        }
        if (!$periodCols) continue;
        foreach ($t['rows'] as $r) {
            if (isTotal($r)) continue;
            $iso = attendanceDateIso($r[$dateCol] ?? '');
            if (!$iso) continue;
            foreach ($periodCols as $i => $pLabel) {
                $st = normalizePeriodStatus($r[$i] ?? '');
                if ($st !== null) $oldMap[$iso][$pLabel] = $st;
            }
        }
    }

    $groups = [];
    foreach ($newTables as $t) {
        $dateCol = find($t['cols'], '/(^|\b)(date|attendance date|day)(\b|$)/i');
        if ($dateCol === null) continue;
        $periodCols = [];
        foreach ($t['cols'] as $i => $head) {
            if (preg_match('/^\s*(?:p|period|hr|hour|h)\s*\d+\s*$/i', $head)) $periodCols[$i] = normalizePeriodLabel($head);
        }
        if (!$periodCols) continue;
        foreach ($t['rows'] as $r) {
            if (isTotal($r)) continue;
            $dateRaw = trim((string)($r[$dateCol] ?? ''));
            $iso = attendanceDateIso($dateRaw);
            if (!$iso) continue;
            $diffTags = [];
            foreach ($periodCols as $i => $pLabel) {
                $st = normalizePeriodStatus($r[$i] ?? '');
                if ($st === null) continue;
                $oldSt = $oldMap[$iso][$pLabel] ?? null;
                if ($oldSt !== $st) {
                    $diffTags[] = [
                        'period' => $pLabel,
                        'status' => $st,
                        'was' => $oldSt,
                        'raw' => trim((string)($r[$i] ?? '')),
                    ];
                }
            }
            if ($diffTags) {
                $groups[] = [
                    'iso' => $iso,
                    'label' => date('d M Y', strtotime($iso)),
                    'tags' => $diffTags,
                ];
            }
        }
    }
    return $groups;
}

// The /today command must use date-wise rows from the ERP dashboard, never cumulative totals.
function sendTodayAttendance(array $tables) {
    $data = extractTodayPeriodData($tables);
    if (!$data['has_entries']) {
        if (!$data['found_date_column']) {
            say("Today's date-wise attendance is not available on the configured ERP Attendance page. The page currently provides overall attendance only; a daily attendance table with a Date column is required. I have not shown overall attendance as today's report.");
        } else {
            say("No attendance entries dated {$data['date_label']} were found in the ERP dashboard.");
        }
        return false;
    }

    if ($data['tags']) {
        $groups = [['label' => $data['date_label'], 'tags' => $data['tags']]];
        sendPeriodTagCard("Today's attendance", $data['date_label'] . ' • Period-by-period status', $groups);
        return true;
    }

    // Fallback when date row exists without recognizable P1/P2 status tokens
    $heads = $data['cols'];
    $rows = [];
    foreach ($data['rows'] as $r) {
        $row = [];
        foreach ($heads as $i => $head) {
            $value = (string)($r[$i] ?? '');
            $c = cell($value);
            if (preg_match('/status|attendance|present|absent|remarks/i', $head)) {
                $st = normalizePeriodStatus($value);
                if ($st === 'Present') $c['c'] = '#16a34a';
                elseif ($st === 'Absent') $c['c'] = '#dc2626';
            }
            $row[] = $c;
        }
        $rows[] = $row;
    }
    if (!canDraw()) sendText("Today's attendance - {$data['date_label']}", $heads, $data['rows']);
    else sendCard("Today's attendance", $data['date_label'] . ' • ERP dashboard entries', $heads, $rows);
    return true;
}

function sendReport($name, array $t) {
    if (!canDraw()) { sendText(trim("$name Report  {$t['title']}"), $t['cols'], $t['rows']); return; }
    if (isAttendance($t) && count($t['rows']) > 1) { sendRings($t); return; }
    $rows = [];
    foreach ($t['rows'] as $r) $rows[] = array_map(function ($v) { return cell($v); }, $r);
    sendCard($name === 'Results' ? 'Result report' : "$name report", $t['title'], $t['cols'], $rows);
}

// Splits text into lines no wider than $max
function fit($s, $max, $size) {
    $lines = []; $line = '';
    foreach (explode(' ', $s) as $word) {
        $try = $line === '' ? $word : "$line $word";
        if ($line !== '' && width($try, $size, true) > $max) { $lines[] = $line; $line = $word; }
        else $line = $try;
    }
    $lines[] = $line;
    return $lines;
}

// Detailed semester attendance log: one row per ERP-posted date, with P1/P2/... period cells.
// Unlike history.json, this reads the full date-wise table directly from the ERP dashboard.
function sendSemesterAttendanceReport(array $tables) {
    foreach ($tables as $t) {
        $dateCol = find($t['cols'], '/^\s*(date|attendance date|day)\s*$/i');
        if ($dateCol === null) continue;
        $periodCols = [];
        foreach ($t['cols'] as $i => $head) {
            if (preg_match('/^\s*P\s*\d+\s*$/i', $head)) $periodCols[] = $i;
        }
        if (!$periodCols) continue;

        // Keep every date supplied by the ERP, including the oldest date in the semester.
        $heads = ['Date'];
        foreach ($periodCols as $i) $heads[] = trim($t['cols'][$i]);
        $rows = [];
        foreach ($t['rows'] as $r) {
            $date = trim((string)($r[$dateCol] ?? ''));
            if ($date === '' || isTotal($r)) continue;
            $row = [cell($date)];
            foreach ($periodCols as $i) {
                $value = trim((string)($r[$i] ?? ''));
                $c = cell($value === '' ? '-' : $value);
                if (preg_match('/^\s*A\b/i', $value) || preg_match('/\babsent\b/i', $value)) $c['c'] = '#dc2626';
                elseif (preg_match('/^\s*P\b/i', $value) || preg_match('/\bpresent\b/i', $value)) $c['c'] = '#16a34a';
                $row[] = $c;
            }
            $rows[] = $row;
        }
        if (!$rows) continue;
        if (!canDraw()) {
            sendText('Attendance report - all semester dates', $heads, array_map(function ($r) { return array_column($r, 'v'); }, $rows));
        } else {
            sendCard('Attendance report', 'All dates posted in the semester • newest first', $heads, $rows);
        }
        return true;
    }
    say("The ERP Attendance page did not contain a date-wise period table (Date, P1, P2, etc.). Please verify that the semester attendance report is available in the configured dashboard page.");
    return false;
}

// ---------- attendance by date ----------
function recordHistory(array $tables) {
    foreach ($tables as $t) {
        if (!isAttendance($t)) continue;
        foreach ($t['rows'] as $r) {
            if (!isTotal($r)) continue;
            $x = stats($t, $r);
            $today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $historyFile = botDir() . '/history.json';
            $curDays = readJson($historyFile);
            if (($curDays[$today] ?? null) === [$x['a'], $x['h']]) return;
            updateJson($historyFile, function (array &$days) use ($today, $x) {
                $days[$today] = [$x['a'], $x['h']];
            });
            return;
        }
    }
}

function sendHistory() {
    $days = readJson(botDir() . '/history.json');
    if (!$days) return;
    ksort($days);
    $targetPct = getStudentTarget();
    $rows = []; $before = null; $last = null;
    foreach ($days as $date => [$a, $h]) {
        $p = $h > 0 ? $a * 100 / $h : 0;
        $change = $before === null ? '-' : sprintf('%+.1f', $p - $before);
        $row = [cell(date('d M Y', strtotime($date))), cell($h), cell($a), cell(number_format($p, 1)), cell($change)];
        $row[3]['c'] = $p >= $targetPct ? '#1b7f4b' : '#b3372f';
        $rows[] = $row; $before = $p; $last = [$a, $h, $p];
    }
    $rows = array_reverse(array_slice($rows, -15)); // newest first
    $heads = ['Date', 'Held', 'Done', '%', 'Change'];
    if (!canDraw()) {
        sendText('Attendance by date', $heads, array_map(function ($r) { return array_column($r, 'v'); }, $rows));
        return;
    }
    [$a, $h, $p] = $last;
    sendCard('Overall attendance by date', 'Newest first, last 15 recorded days', $heads, $rows,
        ['left' => "TOTAL  $a / $h", 'right' => number_format($p, 1) . '%', 'note' => need($a, $h, $targetPct) . '.',
         'c' => $p >= $targetPct ? '#1b7f4b' : '#b3372f']);
}

// ---------- results by semester ----------
// One entry per semester: splits by semester column or banner rows, detects "semister3"/"sem3"/"Semester III" from titles or rows, and avoids duplicate generic "My Results" labels.
function isGenericResultTitle($title) {
    $t = trim((string)$title);
    if ($t === '' || containsMultipleSemesters($t)) return true;
    return (bool)preg_match('/^(my\s+results?|results?|exam\s+results?|academic\s+results?|statement\s+of\s+marks|marks\s+(memo|card|sheet)|grade\s+(card|sheet)|table\s*\d+)$/i', $t);
}

function normalizeDisplaySemLabel($raw) {
    $s = trim((string)$raw);
    if ($s === '' || containsMultipleSemesters($s)) return '';
    // Normalize readable semester label cleanly (e.g. "semister3" / "Sem 3 Current" -> "Semester 3")
    $num = normalizeSemToken($s);
    if (ctype_digit($num) && (int)$num >= 1 && (int)$num <= 8) {
        return "Semester $num";
    }
    return stripos($s, 'sem') === false ? "Semester $s" : $s;
}

function semesters(array $tables) {
    $out = [];
    $semBannerRe = '/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*(?:[1-8](?:st|nd|rd|th)?|viii|vii|vi|iv|v|iii|ii|i)\b|\b(?:[1-8](?:st|nd|rd|th)|viii|vii|vi|iv|v|iii|ii|i)[\s\-_.:]*(?:sem(?:i|e)?ster|sem)\b/i';
    // Strict: ONLY match explicit semester labels (e.g. "Sem 3", "Semester III", "III Sem") or Roman numerals.
    // NEVER match bare digits like "1", "2", ..., "9", "10", "11" from a subject serial-number "#" column!
    $pureSemCellRe = '/^(?:(?:sem(?:i|e)?ster|sem)[\s\-_.:]*(?:[1-8](?:st|nd|rd|th)?|viii|vii|vi|iv|v|iii|ii|i)|(?:[1-8](?:st|nd|rd|th)|viii|vii|vi|iv|v|iii|ii|i)[\s\-_.:]*(?:sem(?:i|e)?ster|sem)|(?:viii|vii|vi|iv|v|iii|ii|i))$/i';
    $serialColRe = '/^\s*(?:#|s\.?\s*no\.?|sr\.?\s*no\.?|sl\.?\s*no\.?|serial|no\.?)\s*$/i';

    foreach ($tables as $n => $t) {
        $metaText = (string)($t['meta_text'] ?? '');
        $title = trim((string)($t['title'] ?? ''));
        $dMeta = (isset($t['dashboard_meta']) && is_array($t['dashboard_meta'])) ? $t['dashboard_meta'] : [];

        // 1. Split by a Semester / Sem / Sem. / Semister / Term column if present
        $i = find($t['cols'], '/\bsem(?:i|e)?ster\b|\bsem\.?(?:\s*(?:no\.?|number|name|code|id))?\b/i', '/exam|date|month|year/i');
        if ($i === null) {
            $i = find($t['cols'], '/\b(?:sem(?:i|e)?ster|sem\.?|term)\b/i', '/date|month/i');
        }
        // Data-driven fallback: detect a NON-serial column (0..2) whose values are mostly explicit semester labels across >= 2 semesters
        if ($i === null && !empty($t['rows'])) {
            $maxCol = min(3, count($t['cols']));
            for ($c = 0; $c < $maxCol; $c++) {
                $colHead = trim((string)($t['cols'][$c] ?? ''));
                if (preg_match($serialColRe, $colHead)) continue;
                $nonSum = 0; $semHits = 0; $distinct = [];
                foreach ($t['rows'] as $r) {
                    if (isSummaryTotalRow($r)) continue;
                    $val = trim((string)($r[$c] ?? ''));
                    if ($val === '') continue;
                    $nonSum++;
                    if (preg_match($pureSemCellRe, $val)) {
                        $tok = normalizeSemToken($val);
                        if (ctype_digit($tok)) {
                            $semHits++;
                            $distinct[$tok] = true;
                        }
                    }
                }
                if ($nonSum >= 2 && count($distinct) >= 2 && ($semHits / $nonSum) >= 0.7) {
                    $i = $c;
                    break;
                }
            }
        }
        if ($i !== null) {
            $groups = [];
            $summaryRows = [];
            foreach ($t['rows'] as $r) {
                $val = trim((string)($r[$i] ?? ''));
                if ($val === '' || isSummaryTotalRow($r)) {
                    $summaryRows[] = $r;
                    continue;
                }
                $key = normalizeSemToken($val);
                if (!ctype_digit($key) || (int)$key < 1 || (int)$key > 8) {
                    // Reject stray numeric values > 8 (e.g. serial #9) so fake "Semester 9" can never be created
                    if (ctype_digit($val) && (int)$val > 8) {
                        $summaryRows[] = $r;
                        continue;
                    }
                    $key = strtolower($val);
                }
                if (!isset($groups[$key])) $groups[$key] = ['raw' => $val, 'rows' => []];
                $groups[$key]['rows'][] = $r;
            }
            if (count($groups) >= 1) {
                foreach ($groups as $g) {
                    $lbl = normalizeDisplaySemLabel($g['raw']);
                    $rowsForSem = $g['rows'];
                    $sliceMeta = '';
                    if (count($groups) === 1) {
                        if ($summaryRows) $rowsForSem = array_merge($rowsForSem, $summaryRows);
                        $sliceMeta = $metaText;
                    }
                    $out[] = [
                        'label' => $lbl ?: ($title ?: 'Table ' . ($n + 1)),
                        'cols' => $t['cols'],
                        'rows' => $rowsForSem,
                        'meta_text' => $sliceMeta,
                        'dashboard_meta' => $dMeta,
                    ];
                }
                continue;
            }
        }

        // 2. Split by single-cell (or repeated-colspan) semester banner rows inside the table (e.g. "Semister 3", "Semester III")
        $bannerSections = [];
        $curLabel = '';
        $curRows = [];
        $foundBanner = false;
        foreach ($t['rows'] as $r) {
            $nonEmpty = array_values(array_filter(array_map(function ($v) { return trim((string)$v); }, $r), function ($v) { return $v !== ''; }));
            $uniqueNonEmpty = array_values(array_unique($nonEmpty));
            if (count($uniqueNonEmpty) === 1 && strlen($uniqueNonEmpty[0]) <= 80 && preg_match($semBannerRe, $uniqueNonEmpty[0])) {
                if ($curRows) $bannerSections[] = ['label' => $curLabel, 'rows' => $curRows];
                $curLabel = normalizeDisplaySemLabel($uniqueNonEmpty[0]);
                $curRows = [];
                $foundBanner = true;
                continue;
            }
            $curRows[] = $r;
        }
        if ($foundBanner) {
            if ($curRows) $bannerSections[] = ['label' => $curLabel, 'rows' => $curRows];
            $multiBanner = count($bannerSections) > 1;
            foreach ($bannerSections as $sec) {
                $out[] = [
                    'label' => $sec['label'] ?: ($title ?: 'Table ' . ($n + 1)),
                    'cols' => $t['cols'],
                    'rows' => $sec['rows'],
                    'meta_text' => $multiBanner ? '' : $metaText,
                    'dashboard_meta' => $dMeta,
                ];
            }
            continue;
        }

        // 3. Single table: prefer real single-semester title; fall back to unambiguous meta/row token, course codes, or active current_sem (single-table pages only)
        $label = $title;
        if (isGenericResultTitle($label)) {
            $label = '';
            $foundToks = [];
            $foundRaw = '';
            $sampleRows = array_map(function ($r) { return implode(' ', $r); }, array_slice($t['rows'], 0, 12));
            foreach (array_merge([$metaText], $sampleRows) as $hay) {
                if ($hay !== '' && !containsMultipleSemesters($hay) && preg_match_all($semBannerRe, $hay, $allM)) {
                    foreach ($allM[0] as $matchStr) {
                        $tok = normalizeSemToken($matchStr);
                        if (ctype_digit($tok)) {
                            $foundToks[$tok] = true;
                            if ($foundRaw === '') $foundRaw = $matchStr;
                        }
                    }
                }
            }
            if (count($foundToks) === 1 && $foundRaw !== '') {
                $label = normalizeDisplaySemLabel($foundRaw);
            } elseif (($codeSem = inferTableSemesterFromRows($t['rows'])) !== '') {
                $label = 'Semester ' . $codeSem;
            } elseif (count($tables) === 1 && !empty($dMeta['current_sem'])) {
                $label = 'Semester ' . $dMeta['current_sem'];
            }
        } else {
            $label = normalizeDisplaySemLabel($label);
        }

        $out[] = [
            'label' => $label ?: 'Table ' . ($n + 1),
            'cols' => $t['cols'],
            'rows' => $t['rows'],
            'meta_text' => $metaText,
            'dashboard_meta' => $dMeta,
        ];
    }

    // 4. Final fallback: if entries still have generic labels (e.g. "My Results" or "Table 1"), assign unused semester numbers sequentially
    $usedNums = [];
    $genericCount = 0;
    foreach ($out as $item) {
        if (isGenericResultTitle($item['label'])) {
            $genericCount++;
        } else {
            $tok = normalizeSemToken($item['label']);
            if (ctype_digit($tok)) $usedNums[(int)$tok] = true;
        }
    }
    if (count($out) > 1 && $genericCount > 0) {
        $seq = 1;
        foreach ($out as &$item) {
            if (isGenericResultTitle($item['label'])) {
                while (isset($usedNums[$seq])) $seq++;
                $item['label'] = "Semester $seq";
                $usedNums[$seq] = true;
                $seq++;
            }
        }
        unset($item);
    }

    return $out;
}

// Percentages in one semester, from a % column or marks and max marks. Never guessed.
function percents(array $t) {
    $p = find($t['cols'], '/%|percent/i');
    $max = find($t['cols'], '/max/i', '/internal|external|mid/i');
    $got = find($t['cols'], '/marks|obtained|secured|^total$/i', '/max|internal|external|mid/i');
    $out = [];
    foreach ($t['rows'] as $r) {
        if (preg_grep('/^\s*(grand\s*)?(total|overall)/i', $r)) continue;
        if ($p !== null) { if (is_numeric($v = trim($r[$p], " %"))) $out[] = (float)$v; }
        elseif ($got !== null && $max !== null && is_numeric($r[$got]) && (float)$r[$max] > 0)
            $out[] = $r[$got] * 100 / $r[$max];
    }
    return $out;
}

// Maps common university letter grades (Indian 10-point & US 4-point) to [gp10, pctApprox, gp4, passed]
function gradeToMetrics($gradeRaw) {
    $g = strtoupper(trim((string)$gradeRaw));
    $g = preg_replace('/\s+/', '', $g);
    $map = [
        'O'  => [10.0, 95.0, 4.00, true],
        'S'  => [10.0, 95.0, 4.00, true],
        'A+' => [9.0,  87.5, 4.00, true],
        'A'  => [8.0,  77.5, 3.60, true],
        'A-' => [8.0,  91.0, 3.70, true],
        'B+' => [7.0,  67.5, 3.30, true],
        'B'  => [6.0,  57.5, 3.00, true],
        'B-' => [6.0,  81.0, 2.70, true],
        'C+' => [5.5,  78.0, 2.30, true],
        'C'  => [5.0,  52.5, 2.00, true],
        'C-' => [5.0,  71.0, 1.70, true],
        'D+' => [4.5,  68.0, 1.30, true],
        'D'  => [4.0,  62.0, 1.00, true],
        'P'  => [4.0,  45.0, 1.00, true],
        'E'  => [4.0,  45.0, 1.00, true],
        'PASS' => [null, null, null, true],
        'F'  => [0.0,  30.0, 0.00, false],
        'AB' => [0.0,  0.0,  0.00, false],
        'ABSENT' => [0.0, 0.0, 0.00, false],
        'FAIL' => [0.0, 30.0, 0.00, false],
        'RA' => [0.0,  30.0, 0.00, false],
    ];
    return $map[$g] ?? null;
}

// Smooth US 4.0 GPA scale conversion from a 0-100 percentage.
function pctToGpa4($percentage) {
    $pct = max(0.0, min(100.0, (float)$percentage));
    if ($pct >= 93.0) return 4.00;
    if ($pct < 60.0) return round(($pct / 60.0) * 1.0, 2);
    $pts = [
        [60, 1.0], [67, 1.3], [70, 1.7], [73, 2.0], [77, 2.3],
        [80, 2.7], [83, 3.0], [87, 3.3], [90, 3.7], [93, 4.0],
    ];
    for ($i = 0; $i < count($pts) - 1; $i++) {
        [$x0, $y0] = $pts[$i];
        [$x1, $y1] = $pts[$i + 1];
        if ($pct >= $x0 && $pct <= $x1) {
            return round($y0 + (($pct - $x0) / ($x1 - $x0)) * ($y1 - $y0), 2);
        }
    }
    return 0.00;
}

function pctToLetterGrade($percentage) {
    $pct = max(0.0, min(100.0, (float)$percentage));
    if ($pct >= 97) return 'A+';
    if ($pct >= 93) return 'A';
    if ($pct >= 90) return 'A-';
    if ($pct >= 87) return 'B+';
    if ($pct >= 83) return 'B';
    if ($pct >= 80) return 'B-';
    if ($pct >= 77) return 'C+';
    if ($pct >= 73) return 'C';
    if ($pct >= 70) return 'C-';
    if ($pct >= 67) return 'D+';
    if ($pct >= 60) return 'D';
    return 'F';
}

function resultStandingLabel($percentage, $gpa4, $allPassed = true) {
    if (!$allPassed) return 'Re-appear / Backlog Pending';
    if ($percentage >= 90 || $gpa4 >= 3.7) return 'Summa Cum Laude · First Class Distinction';
    if ($percentage >= 80 || $gpa4 >= 3.3) return 'Magna Cum Laude · First Class Honors';
    if ($percentage >= 70 || $gpa4 >= 2.7) return 'Cum Laude · First Division';
    if ($percentage >= 60 || $gpa4 >= 2.0) return 'Good Standing · Second Division';
    if ($percentage >= 40) return 'Pass · Satisfactory';
    return 'Below Pass Threshold';
}

function parseResultNum($val) {
    $s = str_replace([",", "%"], "", trim((string)$val));
    if ($s === "" || $s === "-") return null;
    if (preg_match('/^\s*(\d+(?:\.\d+)?)/', $s, $m)) return (float)$m[1];
    return null;
}

// Returns true when text contains two or more distinct semester labels (e.g. a dashboard tab bar
// like "Sem 1 Clear 7.92 SGPA Sem 2 Clear 7.96 SGPA Sem 3 Clear 7.48 SGPA Sem 3 Current").
function containsMultipleSemesters($text) {
    $s = trim((string)$text);
    if ($s === '') return false;
    $romanMap = ['viii' => '8', 'vii' => '7', 'vi' => '6', 'iv' => '4', 'v' => '5', 'iii' => '3', 'ii' => '2', 'i' => '1'];
    $semTokenRe = '/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*([1-8]|viii|vii|vi|iv|v|iii|ii|i)(?:st|nd|rd|th)?\b|\b([1-8]|viii|vii|vi|iv|v|iii|ii|i)(?:st|nd|rd|th)?[\s\-_.:]*(?:sem(?:i|e)?ster|sem)\b/i';
    if (!preg_match_all($semTokenRe, $s, $rm, PREG_SET_ORDER)) return false;
    $toks = [];
    foreach ($rm as $m) {
        $raw = strtolower(trim($m[1] !== '' ? $m[1] : ($m[2] ?? '')));
        $tok = $romanMap[$raw] ?? $raw;
        if (ctype_digit($tok)) $toks[$tok] = true;
    }
    return count($toks) > 1;
}

// Infers a table's semester digit (1..8) from PBSC course codes in its rows (majority vote, ignores year-level 0 codes).
function inferTableSemesterFromRows(array $rows) {
    $counts = [];
    $total = 0;
    foreach ($rows as $r) {
        if (!is_array($r)) continue;
        $joined = implode(' ', array_map('strval', $r));
        if (trim($joined) === '') continue;
        $cs = detectSemFromCourseCode($joined);
        if ($cs !== '' && ctype_digit($cs) && (int)$cs >= 1 && (int)$cs <= 8) {
            $counts[$cs] = ($counts[$cs] ?? 0) + 1;
            $total++;
        }
    }
    if ($total < 2 || !$counts) return '';
    arsort($counts);
    $topSem = (string)key($counts);
    $topCnt = (int)current($counts);
    return ($topCnt >= 2 && ($topCnt / $total) >= 0.5) ? $topSem : '';
}

// Extracts a normalized semester token (1..8) from labels such as "sem3", "semister3", "Semester III", "3rd Sem".
// Requires explicit "sem"/"semister" context before matching Roman numerals so subject titles like "English I" never hijack "Semester 3".
function normalizeSemToken($s) {
    $t = strtolower(trim((string)$s));
    $t = preg_replace('/[^a-z0-9]+/', ' ', $t);
    $t = trim($t);
    if ($t === '' || containsMultipleSemesters($t)) return '';
    $romanMap = ['viii' => '8', 'vii' => '7', 'vi' => '6', 'iv' => '4', 'v' => '5', 'iii' => '3', 'ii' => '2', 'i' => '1'];

    // 1. Explicit "sem"/"semister"/"semester" + Arabic digit (with or without space, e.g. "semister3", "sem 3", "semester 3")
    if (preg_match('/(?:sem(?:i|e)?ster|sem)\s*([1-8])(?:st|nd|rd|th)?\b/i', $t, $m)) {
        return $m[1];
    }
    // 2. Ordinal/Arabic digit followed by "sem"/"semister"/"semester" (e.g. "3rd sem", "3 semester")
    if (preg_match('/\b([1-8])(?:st|nd|rd|th)?\s*(?:sem(?:i|e)?ster|sem)\b/i', $t, $m)) {
        return $m[1];
    }
    // 3. Explicit "sem"/"semister"/"semester" + Roman numeral (e.g. "semester iii", "semisteriii", "sem ii")
    if (preg_match('/(?:sem(?:i|e)?ster|sem)\s*(viii|vii|vi|iv|v|iii|ii|i)\b/i', $t, $m)) {
        $r = strtolower($m[1]);
        if (isset($romanMap[$r])) return $romanMap[$r];
    }
    // 4. Roman numeral followed by "sem"/"semister"/"semester" (e.g. "iii sem")
    if (preg_match('/\b(viii|vii|vi|iv|v|iii|ii|i)\s*(?:sem(?:i|e)?ster|sem)\b/i', $t, $m)) {
        $r = strtolower($m[1]);
        if (isset($romanMap[$r])) return $romanMap[$r];
    }
    // 5. Pure standalone digit or Roman numeral (entire trimmed string)
    if (preg_match('/^([1-8])(?:st|nd|rd|th)?$/i', $t, $m)) {
        return $m[1];
    }
    if (preg_match('/^(viii|vii|vi|iv|v|iii|ii|i)$/i', $t, $m)) {
        $r = strtolower($m[1]);
        if (isset($romanMap[$r])) return $romanMap[$r];
    }
    return $t;
}

function semesterMatchesTarget($label, $value = '', $targetSem = '') {
    $want = normalizeSemToken($targetSem);
    if ($want === '') return true;
    $hay = trim((string)$label . ' ' . (string)$value);
    if ($hay === '') return false;

    if (ctype_digit($want)) {
        // Never match multi-semester tab bars or range labels like "Sem 1 Clear ... Sem 3 Current" or "Sem 1 to 3".
        if (containsMultipleSemesters($hay)) {
            return false;
        }
        $tokLbl = normalizeSemToken($label);
        $tokVal = normalizeSemToken($value);
        if ($tokLbl === $want || $tokVal === $want) {
            return true;
        }
        $n = (int)$want;
        $romans = [1 => 'i', 2 => 'ii', 3 => 'iii', 4 => 'iv', 5 => 'v', 6 => 'vi', 7 => 'vii', 8 => 'viii'];
        $rom = $romans[$n] ?? '';
        if ($rom !== '' && preg_match('/\b(?:(?:sem(?:i|e)?ster|sem)[\s\-_.:]*' . $n . '(?!\d)|(?:sem(?:i|e)?ster|sem)[\s\-_.:]*' . $rom . '\b|' . $rom . '[\s\-_.:]*(?:sem(?:i|e)?ster|sem)|' . $n . '(?:st|nd|rd|th)[\s\-_.:]*(?:sem(?:i|e)?ster|sem))\b/i', $hay)) {
            return true;
        }
        return false;
    }

    $rawTarget = strtolower(preg_replace('/[^a-z0-9]/', '', (string)$targetSem));
    $rawHay = strtolower(preg_replace('/[^a-z0-9]/', '', $hay));
    return $rawTarget !== '' && strpos($rawHay, $rawTarget) !== false;
}

// CBCS 10-point overall letter grade matching the college dashboard scale.
function cbcsLetterFromGp10($gp10) {
    $g = (float)$gp10;
    if ($g >= 9.5) return 'O';
    if ($g >= 8.5) return 'A+';
    if ($g >= 7.5) return 'A';
    if ($g >= 6.5) return 'B+';
    if ($g >= 5.5) return 'B';
    if ($g >= 4.5) return 'C';
    if ($g >= 4.0) return 'P';
    return 'F';
}

// Expected percentage band [minPct, maxPct] for 10-point CBCS letter grades and grade points.
function gradePointBand10($gp10, $letter = '') {
    $g = strtoupper(preg_replace('/\s+/', '', (string)$letter));
    $letterBands = [
        'O'      => [90.0, 100.0],
        'S'      => [90.0, 100.0],
        'A+'     => [80.0, 89.99],
        'A'      => [70.0, 79.99],
        'B+'     => [60.0, 69.99],
        'B'      => [50.0, 59.99],
        'C'      => [45.0, 54.99],
        'P'      => [40.0, 49.99],
        'D'      => [40.0, 49.99],
        'E'      => [40.0, 49.99],
        'F'      => [0.0,  39.99],
        'AB'     => [0.0,  0.0],
        'ABSENT' => [0.0,  0.0],
        'FAIL'   => [0.0,  39.99],
        'RA'     => [0.0,  39.99],
    ];
    if ($g !== '' && isset($letterBands[$g])) return $letterBands[$g];
    if ($gp10 !== null) {
        $gp = (float)$gp10;
        if ($gp >= 9.5) return [90.0, 100.0];
        if ($gp >= 8.5) return [80.0, 89.99];
        if ($gp >= 7.5) return [70.0, 79.99];
        if ($gp >= 6.5) return [60.0, 69.99];
        if ($gp >= 5.5) return [50.0, 59.99];
        if ($gp >= 4.5) return [45.0, 54.99];
        if ($gp >= 4.0) return [40.0, 49.99];
        return [0.0, 39.99];
    }
    return null;
}

// Infers whether a subject has 50 or 100 maximum marks by comparing obtained/50 vs obtained/100
// against the expected percentage band of its grade point and letter grade.
// Returns [maxMarks (50.0|100.0), wasInferred (true)].
function inferSubjectMaxMarks($got, $gp10, $gp4, $letter, $subName = '', $credits = 0.0, $isUsScale = false) {
    $got = (float)$got;
    if ($got > 50.0) return [100.0, true];

    $nameStr = (string)$subName;
    $looksPractical = (bool)preg_match('/\b(lab|practical|viva|project|seminar|workshop|internship|field|training|activity|skill|csp)\b/i', $nameStr)
        || (bool)preg_match('/\b\d{2}[A-Z]{2,5}P\d{2,4}\b/i', $nameStr)
        || ($credits > 0 && $credits <= 2.0);
    $looksTheory = (bool)preg_match('/\b\d{2}[A-Z]{2,5}[LT]\d{2,4}\b/i', $nameStr)
        || ($credits >= 3.0);

    $band = null;
    if ($isUsScale && $gp4 !== null) {
        $g = strtoupper(preg_replace('/\s+/', '', (string)$letter));
        $usBands = [
            'A+' => [97.0, 100.0], 'A' => [93.0, 96.99], 'A-' => [90.0, 92.99],
            'B+' => [87.0, 89.99], 'B' => [83.0, 86.99], 'B-' => [80.0, 82.99],
            'C+' => [77.0, 79.99], 'C' => [73.0, 76.99], 'C-' => [70.0, 72.99],
            'D+' => [67.0, 69.99], 'D' => [60.0, 66.99], 'F'  => [0.0,  59.99],
        ];
        $band = $usBands[$g] ?? null;
    }
    if ($band === null) {
        $band = gradePointBand10($gp10, $letter);
    }

    if ($band !== null) {
        [$bMin, $bMax] = $band;
        $p50 = ($got / 50.0) * 100.0;
        $p100 = ($got / 100.0) * 100.0;
        $dist = function ($p) use ($bMin, $bMax) {
            if ($p >= $bMin && $p <= $bMax) return 0.0;
            return min(abs($p - $bMin), abs($p - $bMax));
        };
        $d50 = $dist($p50);
        $d100 = $dist($p100);
        if (abs($d50 - $d100) > 1.5) {
            return [$d50 < $d100 ? 50.0 : 100.0, true];
        }
        if ($looksPractical && !$looksTheory) return [50.0, true];
        if ($looksTheory && !$looksPractical) return [100.0, true];
        $mid = ($bMin + $bMax) / 2.0;
        if (abs($p50 - $mid) + 1.0 < abs($p100 - $mid)) return [50.0, true];
        return [100.0, true];
    }

    return [$looksPractical && !$looksTheory ? 50.0 : 100.0, true];
}

// Extracts accurate overall Percentage, 10.0 SGPA/CGPA, and subject list directly from the ERP dashboard table.
// Strictly preserves explicit dashboard Grades, Grade Points, SGPA/CGPA, and Pass/Fail status.
function computeResultSummary(array $cols, array $rows, $label = 'Academic Result', $metaText = '', $singleSemesterOnly = false, array $dashboardMeta = []) {
    $nameIdx = find($cols, '/subject|course|paper|title|name/i', '/code|max|marks|grade|credit|result|status|sgpa|cgpa|gpa|%|sem(?:i|e)?ster/i');
    if ($nameIdx === null) $nameIdx = find($cols, '/code/i');
    $codeIdx = find($cols, '/code/i');
    $pctCol = find($cols, '/%|percent/i');
    $maxCol = find($cols, '/max|out\s*of/i', '/internal|external|mid|\bint\.?\b|\bext\.?\b|\bcia\b|\bsee\b/i');
    $gotExclude = '/max|internal|external|\bint\.?\b|\bext\.?\b|\bcia\.?\b|\bsee\b|\bca\b|mid|sessional|sem\s*end|end\s*sem|theory|practical|\blab\b|viva|%|percent|credit|grade|gp|sgpa|cgpa|gpa/i';
    $gotCol = find($cols, '/obtained|secured|total\s*marks|final\s*marks|^total$|^tot\.?$|marks\s*obtained/i', $gotExclude);
    if ($gotCol === null) {
        $gotCol = find($cols, '/marks|score/i', $gotExclude);
    }
    $crCol = find($cols, '/^(?:registered\s*|course\s*|sub(?:ject)?\s*)?credits?$|^\s*cr\.?\s*$/i', '/point|\bcp\b|earned\s*points/i');
    if ($crCol === null) {
        $crCol = find($cols, '/credit|\bcr\.?\b/i', '/point|\bcp\b|earned\s*points/i');
    }
    // Prefer subject-level Grade Point (GP) column over SGPA/CGPA summary columns!
    $gpCol = find($cols, '/grade\s*(?:point|pt)s?|\bg\.?\s*p\.?\b|\bg\.?pts?\b/i', '/credit\s*point|\bcp\b|\bcr\s*[x*]\s*gp\b|\bsgpa\b|\bcgpa\b|\bgpa\b/i');
    if ($gpCol === null) {
        $gpCol = find($cols, $singleSemesterOnly ? '/\bsgpa\b|\bgpa\b/i' : '/\bsgpa\b|\bcgpa\b|\bgpa\b/i', '/credit\s*point|\bcp\b|\bcr\s*[x*]\s*gp\b' . ($singleSemesterOnly ? '|\bcgpa\b|cumulative|overall' : '') . '/i');
    }
    $grCol  = find($cols, '/^\s*(?:final\s*|letter\s*|subject\s*)?(?:grade|gr\.?|grades)\s*$/i', '/point|\bgp\b|\bsgpa\b|\bcgpa\b|\bgpa\b/i');
    $stCol  = find($cols, '/result|status|remarks/i');
    $isUsScaleCol = ($gpCol !== null && (bool)preg_match('/4\.?0/i', (string)($cols[$gpCol] ?? '')));

    $subjects = [];
    $totalGot = 0.0;
    $totalMax = 0.0;
    $totalCredits = 0.0;
    $weightedGp10 = 0.0;
    $weightedGp4 = 0.0;
    $gp10Weight = 0.0;
    $gp4Weight = 0.0;
    $pctSum = 0.0;
    $pctCount = 0;
    $allPassed = true;
    $inferredMaxCount = 0;
    $explicitSummarySgpa = null;
    $explicitSummaryCgpa = null;
    $explicitSummaryPct = null;
    $anyExplicitGp10 = false;
    $anyExplicitLetter = false;

    // Parse explicit SGPA (semester-only) vs CGPA (cumulative) separately from meta_text.
    // Use parseExplicitSemSgpaFromText() so "Cls Avg SGPA", "CGPA", and multi-sem tab bars never corrupt SGPA.
    $targetSemTok = normalizeSemToken((string)$label);
    if (!ctype_digit($targetSemTok)) $targetSemTok = '';
    if ($metaText !== '') {
        $parsedSgpaMeta = parseExplicitSemSgpaFromText($metaText, $targetSemTok);
        if ($parsedSgpaMeta !== null && $parsedSgpaMeta > 0 && $parsedSgpaMeta <= 10.0) {
            $explicitSummarySgpa = $parsedSgpaMeta;
        }
        if (preg_match('/\b(?:cgpa|cumulative\s*gpa|overall\s*gpa)\s*[:=\-]?\s*(\d+(?:\.\d+)?)(?!\s*\/)/i', $metaText, $cm)) {
            $cv = (float)$cm[1];
            if ($cv > 0 && $cv <= 10.0) $explicitSummaryCgpa = $cv;
        }
        if (!$singleSemesterOnly && $explicitSummarySgpa === null && $explicitSummaryCgpa === null) {
            if (preg_match('/\b(?<!cls\s)(?<!class\s)gpa\s*[:=\-]?\s*(\d+(?:\.\d+)?)(?!\s*\/)/i', $metaText, $gm)) {
                $gv = (float)$gm[1];
                if ($gv > 0 && $gv <= 10.0) $explicitSummaryCgpa = $gv;
            }
        }
        if (!$singleSemesterOnly && preg_match('/\b(?:percentage|percent|overall\s*%)\s*[:=\-]?\s*(\d+(?:\.\d+)?)\s*%?/i', $metaText, $pm)) {
            $pv = (float)$pm[1];
            if ($pv > 0 && $pv <= 100.0) $explicitSummaryPct = $pv;
        }
    }

    foreach ($rows as $r) {
        $rowJoined = trim(implode(' ', $r));
        $isSum = (function_exists('isResultFooterRow') && isResultFooterRow($r))
            || isSummaryTotalRow($r)
            || (bool)preg_grep('/^\s*(grand\s*)?(total|overall|cumulative|sgpa|cgpa|semester\s*gpa)\b/i', array_slice($r, 0, 3))
            || (bool)preg_match('/\b(sgpa|cgpa|cumulative\s*gpa|overall\s*gpa)\s*[:=\-]?\s*\d/i', $rowJoined);
        if ($isSum) {
            if (!$singleSemesterOnly) {
                if ($pctCol !== null && ($pv = parseResultNum($r[$pctCol] ?? '')) !== null && $pv > 0 && $pv <= 100.0) {
                    $explicitSummaryPct = $pv;
                } elseif (preg_match('/\b(?:percentage|percent)\s*[:=\-]?\s*(\d+(?:\.\d+)?)\s*%?/i', $rowJoined, $pm)) {
                    $pv = (float)$pm[1];
                    if ($pv > 0 && $pv <= 100.0) $explicitSummaryPct = $pv;
                }
            }
            $rowSgpa = parseExplicitSemSgpaFromText(implode(' | ', array_map('strval', $r)), $targetSemTok);
            if ($rowSgpa !== null && $rowSgpa > 0 && $rowSgpa <= 10.0) {
                $explicitSummarySgpa = $rowSgpa;
            }
            if (preg_match('/\b(?:cgpa|cumulative\s*gpa|overall\s*gpa)\s*[:=\-]?\s*(\d+(?:\.\d+)?)(?!\s*\/)/i', $rowJoined, $cmRow)) {
                $cv = (float)$cmRow[1];
                if ($cv > 0 && $cv <= 10.0) $explicitSummaryCgpa = $cv;
            }
            continue;
        }

        // Skip single-cell semester banner rows inside the body
        $nonEmpty = array_values(array_filter($r, function ($v) { return trim((string)$v) !== ''; }));
        if (count($nonEmpty) === 1 && preg_match('/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*(?:[1-8]|viii|vii|vi|iv|v|iii|ii|i)\b/i', $nonEmpty[0])) {
            continue;
        }

        $subName = $nameIdx !== null ? trim((string)($r[$nameIdx] ?? '')) : '';
        if ($subName === '') {
            foreach ($r as $val) {
                if (trim((string)$val) !== '' && !is_numeric(trim((string)$val))) { $subName = trim((string)$val); break; }
            }
        }
        if ($subName === '') continue;
        $subCode = ($codeIdx !== null && $codeIdx !== $nameIdx) ? trim((string)($r[$codeIdx] ?? '')) : '';
        $subHint = trim($subCode . ' ' . $subName);

        $credits = ($crCol !== null && ($cv = parseResultNum($r[$crCol] ?? '')) !== null && $cv > 0) ? $cv : 1.0;
        $hasRealCredits = ($crCol !== null && parseResultNum($r[$crCol] ?? '') !== null);
        $got = null;
        $max = null;
        $maxInferred = false;
        $pctVal = null;
        $gp10 = null;
        $gp4 = null;
        $letter = $grCol !== null ? strtoupper(trim((string)($r[$grCol] ?? ''))) : '';
        if ($letter === '-' || $letter === '--') $letter = '';
        $passed = true;
        $hasExplicitStatus = false;

        // Parse fraction marks like "88/100" or "44/50"
        if ($gotCol !== null) {
            $rawGot = trim((string)($r[$gotCol] ?? ''));
            if (preg_match('/^(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)$/', str_replace(',', '', $rawGot), $fm)) {
                $got = (float)$fm[1];
                $max = (float)$fm[2];
            } else {
                $got = parseResultNum($rawGot);
            }
        }
        if ($max === null && $maxCol !== null) $max = parseResultNum($r[$maxCol] ?? '');

        // Parse explicit percentage column from dashboard
        if ($pctCol !== null) {
            $pParsed = parseResultNum($r[$pctCol] ?? '');
            if ($pParsed !== null && $pParsed >= 0 && $pParsed <= 100) $pctVal = $pParsed;
        }

        // Parse explicit Grade Point column from dashboard BEFORE max-marks inference.
        if ($gpCol !== null) {
            $gRaw = parseResultNum($r[$gpCol] ?? '');
            if ($gRaw !== null && $gRaw >= 0) {
                if ($gRaw <= 4.0 && $isUsScaleCol) {
                    $gp4 = $gRaw;
                    $gp10 = min(10.0, round(($gRaw / 4.0) * 10.0, 2));
                    $anyExplicitGp10 = true;
                } elseif ($gRaw <= 10.0) {
                    $gp10 = $gRaw;
                    $anyExplicitGp10 = true;
                }
            }
        }

        // Parse explicit Letter Grade column from dashboard (NEVER overwrite it).
        $gm = $letter !== '' ? gradeToMetrics($letter) : null;
        if ($letter !== '') $anyExplicitLetter = true;
        if ($gm !== null) {
            if ($gp10 === null && $gm[0] !== null) $gp10 = $gm[0];
            if ($gp4 === null && $gm[2] !== null && $isUsScaleCol) $gp4 = $gm[2];
            if ($gm[3] === false) {
                $passed = false;
                $hasExplicitStatus = true;
            }
        }

        // Parse explicit Pass/Fail status column from dashboard.
        if ($stCol !== null) {
            $stVal = trim((string)($r[$stCol] ?? ''));
            if (preg_match('/\b(fail|failed|absent|ab|ra|reappear|backlog)\b|^\s*f\s*$/i', $stVal)) {
                $passed = false;
                $hasExplicitStatus = true;
            } elseif (preg_match('/\b(pass|passed|completed|cleared)\b|^\s*p\s*$/i', $stVal)) {
                $passed = true;
                $hasExplicitStatus = true;
            }
        }

        // If obtained marks exist without explicit max marks, infer 50 vs 100 using dashboard GP & Grade.
        if ($got !== null && ($max === null || $max <= 0)) {
            [$max, $maxInferred] = inferSubjectMaxMarks(
                $got,
                $gp10,
                $gp4,
                $letter,
                $subHint,
                $hasRealCredits ? $credits : 0.0,
                $isUsScaleCol
            );
            // Safety guard: if a subject explicitly PASSED on dashboard (or GP >= 4) and got <= 50,
            // never let an inferred max=100 create a bogus <40% FAIL!
            if ($maxInferred && $max == 100.0 && $got <= 50.0 && $got >= 20.0 && ($passed && ($hasExplicitStatus || ($gp10 !== null && $gp10 >= 4.0)))) {
                $p100 = ($got / 100.0) * 100.0;
                if ($p100 < 40.0) $max = 50.0;
            }
            if ($maxInferred) $inferredMaxCount++;
        }

        if ($got !== null && $max !== null && $max > 0) {
            $calcPct = max(0.0, min(100.0, ($got * 100.0) / $max));
            // Guard against partial/sub-component marks columns (e.g. Internal or External only)
            // disagreeing wildly with explicit CBCS grade points / letter grades.
            $marksAgreeWithGrade = true;
            if (!$isUsScaleCol && $pctCol === null && ($gp10 !== null || $letter !== '')) {
                $bandCheck = gradePointBand10($gp10, $letter);
                if ($bandCheck !== null) {
                    if ($passed && $gp10 !== null && $gp10 >= 4.0 && $calcPct < max(0.0, $bandCheck[0] - 15.0)) {
                        $marksAgreeWithGrade = false;
                    } elseif (!$passed && $calcPct > 45.0 && $gp10 !== null && $gp10 <= 0.0) {
                        $marksAgreeWithGrade = false;
                    } elseif ($gp10 !== null && $gp10 >= 6.0 && $calcPct < ($bandCheck[0] - 15.0)) {
                        $marksAgreeWithGrade = false;
                    }
                }
            }
            if ($marksAgreeWithGrade) {
                // Only compute % from marks if dashboard didn't provide an explicit % column
                if ($pctVal === null || $pctCol === null) {
                    $pctVal = $calcPct;
                }
                $totalGot += $got;
                $totalMax += $max;
            } elseif ($pctVal === null && $gp10 !== null) {
                $got = null;
                $max = null;
            }
        }

        // Fill remaining percentage from inline marks ONLY (never fabricate % or GP using a 9.5 factor).
        if ($pctVal === null && $gm !== null && $gm[1] !== null) {
            $pctVal = $gm[1];
        }
        if ($gp4 === null) {
            if ($pctVal !== null) $gp4 = pctToGpa4($pctVal);
            elseif ($gm !== null && $gm[2] !== null) $gp4 = $gm[2];
        }

        // Only infer FAIL from percentage/GP when the dashboard did NOT give an explicit PASS status.
        if (!$hasExplicitStatus) {
            if ($gp10 !== null && $gp10 <= 0.0) $passed = false;
            elseif ($pctVal !== null && $pctVal < 40.0 && !$maxInferred) $passed = false;
        }
        if (!$passed) $allPassed = false;

        if ($letter === '' && $gp10 !== null && !$isUsScaleCol) {
            $letter = cbcsLetterFromGp10($gp10);
        } elseif ($letter === '' && $pctVal !== null) {
            $letter = pctToLetterGrade($pctVal);
        }

        if ($pctVal === null && $gp10 === null) continue;

        $totalCredits += $hasRealCredits ? $credits : 0.0;
        if ($gp10 !== null) { $weightedGp10 += $gp10 * $credits; $gp10Weight += $credits; }
        if ($gp4 !== null)  { $weightedGp4  += $gp4 * $credits;  $gp4Weight  += $credits; }
        if ($pctVal !== null) { $pctSum += $pctVal; $pctCount++; }

        $marksLabel = ($got !== null && $max !== null)
            ? (rtrim(rtrim(number_format($got, 1, '.', ''), '0'), '.') . '/' . rtrim(rtrim(number_format($max, 1, '.', ''), '0'), '.') . ($maxInferred ? '*' : ''))
            : ('Cr ' . rtrim(rtrim(number_format($credits, 1, '.', ''), '0'), '.'));

        $subjects[] = [
            'name' => $subName,
            'code' => $subCode,
            'marks' => $marksLabel,
            'obtained' => $got,
            'max_marks' => $max,
            'max_inferred' => $maxInferred,
            'percentage' => $pctVal !== null ? round($pctVal, 1) : 0.0,
            'gp10' => $gp10 !== null ? round($gp10, 2) : 0.0,
            'gp4' => $gp4 !== null ? round($gp4, 2) : 0.0,
            'credits' => $hasRealCredits ? $credits : 0.0,
            'grade' => $letter !== '' ? $letter : '-',
            'passed' => $passed,
        ];
    }

    // Pull authoritative real-time values straight from dashboard_meta (never mix CGPA with SGPA!)
    $dSemSgpa = ($targetSemTok !== '' && isset($dashboardMeta['sem_sgpas'][$targetSemTok]))
        ? (float)$dashboardMeta['sem_sgpas'][$targetSemTok]
        : null;
    $dActiveSgpa = (isset($dashboardMeta['active_sgpa']) && is_numeric($dashboardMeta['active_sgpa']) && (float)$dashboardMeta['active_sgpa'] > 0)
        ? (float)$dashboardMeta['active_sgpa']
        : null;
    $dCgpa = (isset($dashboardMeta['cgpa']) && is_numeric($dashboardMeta['cgpa']) && (float)$dashboardMeta['cgpa'] > 0)
        ? (float)$dashboardMeta['cgpa']
        : null;

    if ($explicitSummarySgpa === null && $dSemSgpa !== null) {
        $explicitSummarySgpa = $dSemSgpa;
    } elseif ($explicitSummarySgpa === null && $singleSemesterOnly && $dActiveSgpa !== null) {
        if ($targetSemTok === '' || empty($dashboardMeta['current_sem']) || $targetSemTok === (string)$dashboardMeta['current_sem']) {
            $explicitSummarySgpa = $dActiveSgpa;
        }
    }
    if ($explicitSummaryCgpa === null && $dCgpa !== null) {
        $explicitSummaryCgpa = $dCgpa;
    }

    $explicitSummaryGpa = $singleSemesterOnly ? $explicitSummarySgpa : ($explicitSummaryCgpa ?? $explicitSummarySgpa);

    if (!$subjects && $explicitSummaryPct === null && $explicitSummaryGpa === null) return null;

    // Fallback PBSC shifted scale calculation is ONLY used when the HTML has NO official dashboard SGPA at all
    // (e.g. legacy external statement-of-marks portal used by /admin analyze).
    $isPbscShifted = (!$isUsScaleCol && isPbscShiftedGradeScale($rows, $gpCol, $grCol));
    if ($isPbscShifted && $explicitSummarySgpa === null && $subjects) {
        $pbscW = 0.0;
        $pbscWt = 0.0;
        foreach ($subjects as $subItem) {
            $crItem = ((float)($subItem['credits'] ?? 0) > 0) ? (float)$subItem['credits'] : 1.0;
            $subPassed = !empty($subItem['passed']);
            $adjGp = pbscOfficialGp10(
                $subItem['gp10'] ?? null,
                (string)($subItem['grade'] ?? ''),
                !$subPassed
            );
            if ($adjGp !== null) {
                $pbscW += $adjGp * $crItem;
                $pbscWt += $crItem;
            }
        }
        $computedGp10 = ($pbscWt > 0.0) ? ($pbscW / $pbscWt) : 0.0;
    } else {
        $computedGp10 = ($gp10Weight > 0) ? ($weightedGp10 / $gp10Weight) : 0.0;
    }

    // Strictly separate SGPA (this semester) and CGPA (cumulative across semesters).
    $officialSgpa = null;
    $sgpaSource = '';
    if ($explicitSummarySgpa !== null && $explicitSummarySgpa > 0 && $explicitSummarySgpa <= 10.0 && !$isUsScaleCol) {
        $officialSgpa = round($explicitSummarySgpa, 2);
        $sgpaSource = 'dashboard SGPA';
    } elseif ($singleSemesterOnly && $computedGp10 > 0 && empty($dashboardMeta['sem_sgpas']) && $dCgpa === null) {
        $officialSgpa = round($computedGp10, 2);
        $sgpaSource = $totalCredits > 0 ? 'computed Σ(Cr×GP)/ΣCr' : 'computed GP avg';
    }

    $officialCgpa = null;
    $cgpaSource = '';
    if ($explicitSummaryCgpa !== null && $explicitSummaryCgpa > 0 && $explicitSummaryCgpa <= 10.0 && !$isUsScaleCol) {
        $officialCgpa = round($explicitSummaryCgpa, 2);
        $cgpaSource = 'dashboard CGPA';
    }

    if ($singleSemesterOnly) {
        $display10 = $officialSgpa ?? 0.0;
        $gpaSource = $sgpaSource !== '' ? $sgpaSource : 'not on dashboard';
    } else {
        $display10 = $officialCgpa ?? $officialSgpa ?? ($computedGp10 > 0 ? round($computedGp10, 2) : 0.0);
        $gpaSource = $cgpaSource !== '' ? $cgpaSource : ($sgpaSource !== '' ? $sgpaSource : 'computed');
    }

    $percentage = 0.0;
    if ($explicitSummaryPct !== null && $explicitSummaryPct > 0) {
        $percentage = $explicitSummaryPct;
    } elseif ($totalMax > 0) {
        $percentage = ($totalGot * 100.0) / $totalMax;
    } elseif ($pctCount > 0) {
        $percentage = $pctSum / $pctCount;
    }

    $gpa4 = $gp4Weight > 0 ? ($weightedGp4 / $gp4Weight) : pctToGpa4($percentage);
    $percentage = round(max(0.0, min(100.0, $percentage)), 2);
    $display10 = round(max(0.0, min(10.0, $display10)), 2);
    $gpa4 = round(max(0.0, min(4.0, $gpa4)), 2);
    $letterGrade = (!$isUsScaleCol && ($anyExplicitGp10 || $anyExplicitLetter || $officialSgpa !== null || $officialCgpa !== null))
        ? ($allPassed ? cbcsLetterFromGp10($display10 > 0 ? $display10 : ($percentage / 10.0)) : 'F')
        : pctToLetterGrade($percentage);
    $standing = resultStandingLabel($percentage, $gpa4, $allPassed);

    return [
        'label' => $label,
        'percentage' => $percentage,
        'gpa4' => $gpa4,
        'cgpa10' => $officialCgpa !== null ? $officialCgpa : ($singleSemesterOnly ? null : $display10),
        'sgpa' => $officialSgpa,
        'display10' => $display10,
        'sgpa_source' => $sgpaSource,
        'cgpa_source' => $cgpaSource,
        'is_single_semester' => (bool)$singleSemesterOnly,
        'gpa_source' => $gpaSource,
        'total_obtained' => $totalGot,
        'total_max' => $totalMax,
        'total_credits' => $totalCredits,
        'inferred_max_count' => $inferredMaxCount,
        'letter_grade' => $letterGrade,
        'standing' => $standing,
        'passed' => $allPassed && ($percentage >= 40.0 || $display10 >= 4.0),
        'dashboard_meta' => $dashboardMeta,
        'subjects' => $subjects,
    ];
}

// Draws a smooth horizontal progress bar inside the result summary card.
function drawBar($im, $x, $y, $w, $h, $fraction, $trackHex, $fillHex) {
    $f = max(0.0, min(1.0, (float)$fraction));
    box($im, $x, $y, $x + $w, $y + $h, $trackHex, $h / 2);
    if ($f > 0) {
        $fw = max($h, $w * $f);
        box($im, $x, $y, $x + $fw, $y + $h, $fillHex, $h / 2);
    }
}

// Sends a high-resolution PBSCERP Navy & Gold Academic Result Summary Card image using
// strictly the 10.0 GPA scale with real-time SGPA & CGPA read directly from the ERP dashboard.
function sendResultSummaryCard(array $summary, $roll = '') {
    $subCount = count($summary['subjects']);
    $maxShown = min(15, $subCount);
    $extraCount = max(0, $subCount - $maxShown);
    $isOverallMulti = empty($summary['is_single_semester']) && (stripos((string)($summary['label'] ?? ''), 'Overall') !== false);
    $firstColHeader = $isOverallMulti ? 'Semester' : 'Subject';
    $itemWord = $isOverallMulti ? 'semester(s)' : 'subject(s)';
    $pctCardTitle = $isOverallMulti ? 'Overall / Sem %' : 'Semester Percentage';

    $sgpaVal = (isset($summary['sgpa']) && is_numeric($summary['sgpa']) && (float)$summary['sgpa'] > 0)
        ? (float)$summary['sgpa']
        : null;
    $cgpaVal = (isset($summary['cgpa10']) && is_numeric($summary['cgpa10']) && (float)$summary['cgpa10'] > 0)
        ? (float)$summary['cgpa10']
        : null;
    $display10 = $isOverallMulti
        ? ($cgpaVal ?? $sgpaVal ?? (float)($summary['display10'] ?? 0))
        : ($sgpaVal ?? (float)($summary['display10'] ?? 0));

    $pctStr = number_format((float)$summary['percentage'], 2) . '%';
    $sgpaDisplay = $sgpaVal !== null ? number_format($sgpaVal, 2) : 'N/A';
    $cgpaDisplay = $cgpaVal !== null ? number_format($cgpaVal, 2) : 'N/A';
    $sgpaSourceLabel = ($sgpaVal !== null)
        ? (!empty($summary['sgpa_source']) ? ucfirst($summary['sgpa_source']) : 'From ERP Dashboard')
        : 'Not shown on dashboard';
    $cgpaSourceLabel = ($cgpaVal !== null)
        ? (!empty($summary['cgpa_source']) ? ucfirst($summary['cgpa_source']) : 'From ERP Dashboard')
        : 'Not shown on dashboard';
    $statusText = !empty($summary['passed']) ? 'PASSED' : 'FAIL / BACKLOG';
    $ringColor = empty($summary['passed']) ? '#dc2626' : ($summary['percentage'] >= 60.0 ? '#16a34a' : '#eab308');

    $totalGotStr = rtrim(rtrim(number_format((float)($summary['total_obtained'] ?? 0), 1, '.', ''), '0'), '.');
    $totalMaxStr = rtrim(rtrim(number_format((float)($summary['total_max'] ?? 0), 1, '.', ''), '0'), '.');
    $totalCrVal = (float)($summary['total_credits'] ?? 0);
    $totalCrStr = $totalCrVal > 0 ? rtrim(rtrim(number_format($totalCrVal, 1, '.', ''), '0'), '.') : '-';
    $totalMarksCell = ($summary['total_max'] > 0) ? "$totalGotStr/$totalMaxStr" : '-';

    if (!canDraw()) {
        $msg = "RESULT SUMMARY CARD" . ($roll !== '' ? " ($roll)" : '') . "\n"
            . $summary['label'] . "\n\n";
        if ($sgpaVal !== null) $msg .= "SGPA (10.0 Scale): $sgpaDisplay / 10.00 ($sgpaSourceLabel)\n";
        if ($cgpaVal !== null) $msg .= "CGPA (10.0 Scale): $cgpaDisplay / 10.00 ($cgpaSourceLabel)\n";
        if ($summary['percentage'] > 0) $msg .= "$pctCardTitle: $pctStr\n";
        if ($totalCrVal > 0) $msg .= "Total Credits: $totalCrStr\n";
        $msg .= "Letter Grade: {$summary['letter_grade']}\n"
            . "Status: $statusText · {$summary['standing']}";
        if ($summary['total_max'] > 0) {
            $msg .= "\nTotal Marks: $totalGotStr / $totalMaxStr";
        }
        if ($subCount > 0) {
            $msg .= "\n\n$firstColHeader Breakdown:";
            foreach ($summary['subjects'] as $sub) {
                $crV = (float)($sub['credits'] ?? 0);
                $crL = $crV > 0 ? rtrim(rtrim(number_format($crV, 1, '.', ''), '0'), '.') : '-';
                $stL = !empty($sub['passed']) ? 'PASS' : 'FAIL';
                $gpLabel = $isOverallMulti ? 'SGPA' : 'GP';
                $pctPart = ($sub['percentage'] > 0) ? (' | ' . number_format((float)$sub['percentage'], 1) . '%') : '';
                $msg .= "\n• {$sub['name']}: {$sub['marks']} | Cr $crL$pctPart | $gpLabel " . number_format((float)$sub['gp10'], 2) . " | {$sub['grade']} | $stL";
            }
        }
        say($msg);
        return;
    }

    $W = 1120;
    $headerH = 148;
    $metricH = 212;
    $statusH = 54;
    $rowH = 44;
    $tableHeadH = 42;
    $totalsRowH = 46;
    $tableH = $maxShown > 0 ? ($tableHeadH + $maxShown * $rowH + $totalsRowH + ($extraCount > 0 ? 30 : 8)) : 0;
    $footerH = 66;
    $H = $headerH + 28 + $metricH + 18 + $statusH + ($tableH > 0 ? 22 + $tableH : 0) + 26 + $footerH;

    $im = canvas($W, $H, '#eef2f7');

    // PBSCERP Brand Navy Header + Crisp Gold Divider
    box($im, 0, 0, $W, $headerH - 6, '#0f2547');
    box($im, 0, $headerH - 6, $W, $headerH, '#eab308');

    $titleTop = $roll !== '' ? "RESULT SUMMARY  ·  $roll" : 'RESULT SUMMARY CARD';
    text($im, 42, 42, $titleTop, 30, '#ffffff', true, 'l');
    text($im, 42, 82, fit($summary['label'], 760, 17)[0], 17, '#facc15', true, 'l');
    $dateIst = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A') . ' IST';
    text($im, 42, 114, "P.B. Siddhartha College of Arts & Science  •  ERP Dashboard  •  $dateIst", 13, '#cbd5e1', false, 'l');

    // Right gold grade medallion
    box($im, $W - 186, 28, $W - 42, 114, '#eab308', 16);
    box($im, $W - 183, 31, $W - 45, 111, '#fef9c3', 13);
    text($im, $W - 114, 58, $summary['letter_grade'], 36, '#0f2547', true, 'm');
    text($im, $W - 114, 96, 'OVERALL GRADE', 10, '#0f2547', true, 'm');

    // Hero 3-Column Metrics Row: Circular Percentage Ring | SGPA (10.0) | CGPA (10.0)
    $my = $headerH + 28;
    $padX = 36;
    $gap = 20;
    $cardW = ($W - $padX * 2 - $gap * 2) / 3;

    // 1. Overall/Semester Percentage Card with smooth circular percentage ring
    $c1 = $padX;
    box($im, $c1, $my, $c1 + $cardW, $my + $metricH, '#0f2547', 16);
    box($im, $c1 + 2, $my + 2, $c1 + $cardW - 2, $my + $metricH - 2, '#ffffff', 14);
    text($im, $c1 + 22, $my + 28, $pctCardTitle, 14, '#64748b', true, 'l');
    ring($im, $c1 + 78, $my + 114, 52, 12, $summary['percentage'], 20, $ringColor);
    text($im, $c1 + 148, $my + 92, $pctStr, 30, '#0f2547', true, 'l');
    $marksNote = $summary['total_max'] > 0
        ? "$totalGotStr / $totalMaxStr marks"
        : "$subCount " . $itemWord;
    text($im, $c1 + 148, $my + 128, $marksNote, 13, '#475569', false, 'l');
    text($im, $c1 + 148, $my + 150, 'Grade ' . $summary['letter_grade'] . ($totalCrVal > 0 ? "  •  $totalCrStr Cr" : ''), 13, '#1e3a8a', true, 'l');
    drawBar($im, $c1 + 22, $my + $metricH - 26, $cardW - 44, 8, $summary['percentage'] / 100.0, '#e2e8f0', $ringColor);

    // 2 & 3: Strictly separate 10.0-scale SGPA and CGPA from real-time ERP dashboard (NO 4.0 GPA scale!)
    $c2 = $padX + $cardW + $gap;
    $c3 = $padX + ($cardW + $gap) * 2;
    if ($isOverallMulti) {
        $box2Title = 'Overall CGPA (10.0 Scale)';
        $box2Val = $cgpaDisplay;
        $box2Num = $cgpaVal ?? 0.0;
        $box2Sub = $cgpaSourceLabel;
        $box2Bar = '#eab308';

        $box3Title = !empty($summary['latest_sem_label']) ? ($summary['latest_sem_label'] . ' SGPA (10.0)') : 'Latest SGPA (10.0 Scale)';
        $box3Val = $sgpaDisplay;
        $box3Num = $sgpaVal ?? 0.0;
        $box3Sub = $sgpaSourceLabel;
        $box3Bar = '#1e3a8a';
    } else {
        $box2Title = 'Semester SGPA (10.0 Scale)';
        $box2Val = $sgpaDisplay;
        $box2Num = $sgpaVal ?? 0.0;
        $box2Sub = $sgpaSourceLabel;
        $box2Bar = '#eab308';

        $box3Title = 'Overall CGPA (10.0 Scale)';
        $box3Val = $cgpaDisplay;
        $box3Num = $cgpaVal ?? 0.0;
        $box3Sub = $cgpaSourceLabel;
        $box3Bar = '#1e3a8a';
    }

    box($im, $c2, $my, $c2 + $cardW, $my + $metricH, '#cbd5e1', 16);
    box($im, $c2 + 1, $my + 1, $c2 + $cardW - 1, $my + $metricH - 1, '#ffffff', 15);
    text($im, $c2 + 24, $my + 28, $box2Title, 14, '#64748b', true, 'l');
    text($im, $c2 + 24, $my + 98, $box2Val, 48, '#0f2547', true, 'l');
    $b2W = width($box2Val, 48, true);
    text($im, $c2 + 24 + $b2W + 8, $my + 108, '/ 10.00', 18, '#eab308', true, 'l');
    text($im, $c2 + 24, $my + 150, $box2Sub, 13, '#475569', false, 'l');
    drawBar($im, $c2 + 24, $my + $metricH - 26, $cardW - 48, 8, $box2Num / 10.0, '#e2e8f0', $box2Bar);

    box($im, $c3, $my, $c3 + $cardW, $my + $metricH, '#cbd5e1', 16);
    box($im, $c3 + 1, $my + 1, $c3 + $cardW - 1, $my + $metricH - 1, '#ffffff', 15);
    text($im, $c3 + 24, $my + 28, $box3Title, 14, '#64748b', true, 'l');
    text($im, $c3 + 24, $my + 98, $box3Val, 48, '#0f2547', true, 'l');
    $b3W = width($box3Val, 48, true);
    text($im, $c3 + 24 + $b3W + 8, $my + 108, '/ 10.00', 18, '#eab308', true, 'l');
    text($im, $c3 + 24, $my + 150, $box3Sub, 13, '#475569', false, 'l');
    drawBar($im, $c3 + 24, $my + $metricH - 26, $cardW - 48, 8, $box3Num / 10.0, '#e2e8f0', $box3Bar);

    // Status Banner (explicit PASS/FAIL label + standing — vivid green/red)
    $sy = $my + $metricH + 18;
    $stBg = !empty($summary['passed']) ? '#dcfce7' : '#fee2e2';
    $stBorder = !empty($summary['passed']) ? '#16a34a' : '#dc2626';
    $stFg = !empty($summary['passed']) ? '#15803d' : '#b91c1c';
    box($im, $padX, $sy, $W - $padX, $sy + $statusH, $stBorder, 12);
    box($im, $padX + 2, $sy + 2, $W - $padX - 2, $sy + $statusH - 2, $stBg, 10);
    text($im, $padX + 22, $sy + $statusH / 2, $statusText, 15, $stFg, true, 'l');
    text($im, $W - $padX - 22, $sy + $statusH / 2, $summary['standing'], 15, '#0f2547', true, 'r');

    // Tabular Marks Grid: Subject/Semester | Score | Cr | % | SGPA / GP (10) | Grade | Status (PASS/FAIL)
    if ($maxShown > 0) {
        $ty = $sy + $statusH + 22;
        box($im, $padX, $ty, $W - $padX, $ty + $tableH, '#cbd5e1', 14);
        box($im, $padX + 1, $ty + 1, $W - $padX - 1, $ty + $tableH - 1, '#ffffff', 13);

        $colNameX   = $padX + 24;
        $colScoreR  = $W - $padX - 432;
        $colCrR     = $W - $padX - 348;
        $colPctR    = $W - $padX - 260;
        $colGpaR    = $W - $padX - 180;
        $colGrR     = $W - $padX - 108;
        $colStatR   = $W - $padX - 24;

        text($im, $colNameX, $ty + 22, $firstColHeader, 13, '#0f2547', true, 'l');
        text($im, $colScoreR, $ty + 22, 'Score', 13, '#0f2547', true, 'r');
        text($im, $colCrR, $ty + 22, 'Cr', 13, '#0f2547', true, 'r');
        text($im, $colPctR, $ty + 22, '%', 13, '#0f2547', true, 'r');
        text($im, $colGpaR, $ty + 22, $isOverallMulti ? 'SGPA (10)' : 'GP (10)', 13, '#0f2547', true, 'r');
        text($im, $colGrR, $ty + 22, 'Grade', 13, '#0f2547', true, 'r');
        text($im, $colStatR, $ty + 22, 'Status', 13, '#0f2547', true, 'r');
        box($im, $padX + 14, $ty + $tableHeadH, $W - $padX - 14, $ty + $tableHeadH + 2, '#eab308');

        for ($i = 0; $i < $maxShown; $i++) {
            $sub = $summary['subjects'][$i];
            $ry = $ty + $tableHeadH + 2 + $i * $rowH;
            if ($i % 2 === 1) box($im, $padX + 12, $ry, $W - $padX - 12, $ry + $rowH, '#f8fafc', 6);
            $midY = $ry + $rowH / 2;
            $subLabel = fit($sub['name'], 490, 14)[0];
            $crVal = (float)($sub['credits'] ?? 0);
            $crLabel = $crVal > 0 ? rtrim(rtrim(number_format($crVal, 1, '.', ''), '0'), '.') : '-';
            $isSubPass = !empty($sub['passed']);
            $subStatusColor = $isSubPass ? '#16a34a' : '#dc2626';
            $pctCell = ((float)($sub['percentage'] ?? 0) > 0) ? (number_format((float)$sub['percentage'], 1) . '%') : '-';
            $gpCell = ((float)($sub['gp10'] ?? 0) > 0) ? number_format((float)$sub['gp10'], $isOverallMulti ? 2 : 1) : '-';
            text($im, $colNameX, $midY, $subLabel, 14, '#0f172a', true, 'l');
            text($im, $colScoreR, $midY, $sub['marks'], 13, '#475569', false, 'r');
            text($im, $colCrR, $midY, $crLabel, 13, '#475569', false, 'r');
            text($im, $colPctR, $midY, $pctCell, 13, '#0f2547', true, 'r');
            text($im, $colGpaR, $midY, $gpCell, 13, '#475569', false, 'r');
            text($im, $colGrR, $midY, $sub['grade'], 13, $subStatusColor, true, 'r');
            text($im, $colStatR, $midY, $isSubPass ? 'PASS' : 'FAIL', 12, $subStatusColor, true, 'r');
        }

        // Totals / Overall summary footer row inside the tabular marks grid
        $totY = $ty + $tableHeadH + 2 + $maxShown * $rowH;
        box($im, $padX + 12, $totY, $W - $padX - 12, $totY + 2, '#0f2547');
        box($im, $padX + 12, $totY + 2, $W - $padX - 12, $totY + $totalsRowH, '#eef2f7', 6);
        $totMidY = $totY + $totalsRowH / 2 + 1;
        $totLabel = $isOverallMulti ? 'OVERALL CGPA' : 'SEMESTER TOTAL';
        $totStatColor = !empty($summary['passed']) ? '#16a34a' : '#dc2626';
        $totGpaCell = $display10 > 0 ? number_format($display10, 2) : '-';
        text($im, $colNameX, $totMidY, $totLabel, 13, '#0f2547', true, 'l');
        text($im, $colScoreR, $totMidY, $totalMarksCell, 13, '#0f2547', true, 'r');
        text($im, $colCrR, $totMidY, $totalCrStr, 13, '#0f2547', true, 'r');
        text($im, $colPctR, $totMidY, $pctStr, 13, '#0f2547', true, 'r');
        text($im, $colGpaR, $totMidY, $totGpaCell, 13, '#0f2547', true, 'r');
        text($im, $colGrR, $totMidY, $summary['letter_grade'], 13, $totStatColor, true, 'r');
        text($im, $colStatR, $totMidY, !empty($summary['passed']) ? 'PASS' : 'FAIL', 12, $totStatColor, true, 'r');

        if ($extraCount > 0) {
            text($im, $colNameX, $totY + $totalsRowH + 15, "+$extraCount additional $itemWord included in totals", 12, '#64748b', false, 'l');
        }
    }

    // Bottom Navy Footer
    $fy = $H - $footerH;
    box($im, 0, $fy, $W, $H, '#0f2547');
    $footerNote = "10.0 GPA Scale  •  Official SGPA & CGPA read directly from PBSCERP Dashboard";
    text($im, 42, $fy + $footerH / 2, $footerNote, 12, '#cbd5e1', false, 'l');
    text($im, $W - 42, $fy + $footerH / 2, 'PBSCERP Bot  •  Developed by Chandu Akoju', 12, '#facc15', true, 'r');

    sendImage($im);
    imagedestroy($im);
}

// Aggregates all declared semesters from the ERP dashboard into one overall summary card.
// Always uses the real-time dashboard CGPA and per-semester tab SGPAs directly (never recalculates manually).
function computeOverallCumulativeSummary(array $sems) {
    $summaries = [];
    $sharedDashboardMeta = [];
    foreach ($sems as $sem) {
        $dMeta = (isset($sem['dashboard_meta']) && is_array($sem['dashboard_meta'])) ? $sem['dashboard_meta'] : [];
        if (!$sharedDashboardMeta && $dMeta) $sharedDashboardMeta = $dMeta;
        $s = computeResultSummary($sem['cols'], $sem['rows'], $sem['label'], (string)($sem['meta_text'] ?? ''), true, $dMeta);
        if ($s !== null) $summaries[] = $s;
    }
    if (!$summaries && empty($sharedDashboardMeta['sem_sgpas']) && empty($sharedDashboardMeta['cgpa'])) return null;

    $tabSgpas = is_array($sharedDashboardMeta['sem_sgpas'] ?? null) ? $sharedDashboardMeta['sem_sgpas'] : [];
    $tabStatus = is_array($sharedDashboardMeta['sem_status'] ?? null) ? $sharedDashboardMeta['sem_status'] : [];
    $officialCgpa = (isset($sharedDashboardMeta['cgpa']) && is_numeric($sharedDashboardMeta['cgpa']) && (float)$sharedDashboardMeta['cgpa'] > 0)
        ? round((float)$sharedDashboardMeta['cgpa'], 2)
        : null;

    // Index parsed table summaries by normalized semester number (1, 2, 3...) without letting duplicate/empty entries overwrite real data
    $bySem = [];
    foreach ($summaries as $s) {
        $tok = normalizeSemToken((string)($s['label'] ?? ''));
        if (!ctype_digit($tok)) continue;
        if (!isset($bySem[$tok]) || count($s['subjects'] ?? []) > count($bySem[$tok]['subjects'] ?? [])) {
            $bySem[$tok] = $s;
        }
    }

    // Build ordered list of semester keys combining parsed tables + dashboard tab SGPAs (strictly 1..8)
    $allSemKeys = array_unique(array_merge(array_keys($tabSgpas), array_keys($bySem)));
    $allSemKeys = array_values(array_filter($allSemKeys, function ($k) { return ctype_digit((string)$k) && (int)$k >= 1 && (int)$k <= 8; }));
    sort($allSemKeys, SORT_NUMERIC);

    // If only 1 semester exists overall and no multi-sem tabs, just return that semester summary directly.
    if (count($allSemKeys) <= 1 && count($summaries) === 1 && count($tabSgpas) <= 1) {
        return $summaries[0];
    }

    $totalGot = 0.0;
    $totalMax = 0.0;
    $totalCredits = 0.0;
    $inferredMaxCount = 0;
    $allPassed = true;
    $wPct = 0.0;
    $weightTotal = 0.0;
    $semRows = [];
    $latestSemLabel = '';
    $latestSemSgpa = null;

    if ($allSemKeys) {
        foreach ($allSemKeys as $semNum) {
            $s = $bySem[$semNum] ?? null;
            $tabSgpa = isset($tabSgpas[$semNum]) ? (float)$tabSgpas[$semNum] : null;
            $stInfo = $tabStatus[$semNum] ?? null;

            $semSgpa = $tabSgpa ?? ($s['sgpa'] ?? null);
            $semPassed = $stInfo !== null ? !empty($stInfo['passed']) : ($s !== null ? !empty($s['passed']) : true);
            $failBadge = ($stInfo !== null && !empty($stInfo['failed_count'])) ? ($stInfo['failed_count'] . ' F') : '';

            $got = $s ? (float)($s['total_obtained'] ?? 0) : 0.0;
            $max = $s ? (float)($s['total_max'] ?? 0) : 0.0;
            $cr = $s ? (float)($s['total_credits'] ?? 0) : 0.0;
            $pctVal = $s ? (float)($s['percentage'] ?? 0) : 0.0;

            $totalGot += $got;
            $totalMax += $max;
            $totalCredits += $cr;
            if ($s) $inferredMaxCount += (int)($s['inferred_max_count'] ?? 0);
            if (!$semPassed) $allPassed = false;
            if ($pctVal > 0) {
                $w = $cr > 0 ? $cr : 1.0;
                $wPct += $pctVal * $w;
                $weightTotal += $w;
            }

            $marksLabel = $max > 0
                ? (rtrim(rtrim(number_format($got, 1, '.', ''), '0'), '.') . '/' . rtrim(rtrim(number_format($max, 1, '.', ''), '0'), '.'))
                : ($failBadge !== '' ? $failBadge : ($semPassed ? 'Cleared' : 'Backlog'));
            $gradeLabel = !$semPassed ? 'F' : ($semSgpa !== null ? cbcsLetterFromGp10($semSgpa) : ($s['letter_grade'] ?? '-'));

            $semRows[] = [
                'name' => 'Semester ' . $semNum,
                'code' => '',
                'marks' => $marksLabel,
                'obtained' => $got,
                'max_marks' => $max,
                'max_inferred' => $s ? !empty($s['inferred_max_count']) : false,
                'percentage' => $pctVal > 0 ? round($pctVal, 1) : 0.0,
                'gp10' => $semSgpa !== null ? round($semSgpa, 2) : 0.0,
                'gp4' => 0.0,
                'credits' => $cr,
                'grade' => $gradeLabel,
                'passed' => $semPassed,
            ];
            if ($semSgpa !== null) {
                $latestSemLabel = 'Sem ' . $semNum;
                $latestSemSgpa = round($semSgpa, 2);
            }
        }
    } else {
        foreach ($summaries as $s) {
            $got = (float)($s['total_obtained'] ?? 0);
            $max = (float)($s['total_max'] ?? 0);
            $cr = (float)($s['total_credits'] ?? 0);
            $subCount = count($s['subjects'] ?? []);
            $w = $cr > 0 ? $cr : max(1.0, (float)$subCount);
            $totalGot += $got;
            $totalMax += $max;
            $totalCredits += $cr;
            $inferredMaxCount += (int)($s['inferred_max_count'] ?? 0);
            if (empty($s['passed'])) $allPassed = false;
            $wPct += ((float)($s['percentage'] ?? 0)) * $w;
            $weightTotal += $w;
            $semSgpa = $s['sgpa'] ?? null;
            $marksLabel = $max > 0
                ? (rtrim(rtrim(number_format($got, 1, '.', ''), '0'), '.') . '/' . rtrim(rtrim(number_format($max, 1, '.', ''), '0'), '.'))
                : ($cr > 0 ? ('Cr ' . rtrim(rtrim(number_format($cr, 1, '.', ''), '0'), '.')) : "$subCount subj");
            $semRows[] = [
                'name' => (string)($s['label'] ?? 'Semester'),
                'code' => '',
                'marks' => $marksLabel,
                'obtained' => $got,
                'max_marks' => $max,
                'max_inferred' => !empty($s['inferred_max_count']),
                'percentage' => round((float)($s['percentage'] ?? 0), 1),
                'gp10' => $semSgpa !== null ? round((float)$semSgpa, 2) : 0.0,
                'gp4' => 0.0,
                'credits' => $cr,
                'grade' => (string)($s['letter_grade'] ?? '-'),
                'passed' => !empty($s['passed']),
            ];
            if ($semSgpa !== null) {
                $latestSemLabel = (string)($s['label'] ?? 'Latest Sem');
                $latestSemSgpa = round((float)$semSgpa, 2);
            }
        }
    }

    if (isset($sharedDashboardMeta['backlogs']) && (int)$sharedDashboardMeta['backlogs'] > 0) {
        $allPassed = false;
    }

    $percentage = $totalMax > 0
        ? (($totalGot * 100.0) / $totalMax)
        : ($weightTotal > 0 ? ($wPct / $weightTotal) : 0.0);
    $percentage = round(max(0.0, min(100.0, $percentage)), 2);

    $cgpa10 = $officialCgpa;
    $cgpaSource = $officialCgpa !== null ? 'dashboard CGPA' : '';
    $sgpaSource = $latestSemSgpa !== null ? 'dashboard SGPA' : '';
    $display10 = $cgpa10 ?? $latestSemSgpa ?? 0.0;
    $letterGrade = $allPassed ? cbcsLetterFromGp10($display10 > 0 ? $display10 : ($percentage / 10.0)) : 'F';
    $backlogCount = isset($sharedDashboardMeta['backlogs']) ? (int)$sharedDashboardMeta['backlogs'] : 0;
    $standing = $allPassed
        ? (count($semRows) . ' / ' . count($semRows) . ' Semesters Cleared')
        : ($backlogCount > 0 ? "$backlogCount Backlog(s) Pending" : 'Backlog Pending');

    return [
        'label' => 'Overall Cumulative Result (' . count($semRows) . ' Semesters)',
        'percentage' => $percentage,
        'gpa4' => 0.0,
        'cgpa10' => $cgpa10,
        'sgpa' => $latestSemSgpa,
        'display10' => $display10,
        'latest_sem_label' => $latestSemLabel,
        'sgpa_source' => $sgpaSource,
        'cgpa_source' => $cgpaSource,
        'total_obtained' => $totalGot,
        'total_max' => $totalMax,
        'total_credits' => $totalCredits,
        'inferred_max_count' => $inferredMaxCount,
        'letter_grade' => $letterGrade,
        'standing' => $standing,
        'passed' => $allPassed,
        'is_single_semester' => false,
        'dashboard_meta' => $sharedDashboardMeta,
        'subjects' => $semRows,
    ];
}

// Sends per-semester summary + table cards followed by the overall cumulative image (or ONLY the final overall image when $overallOnly is true, or ONLY the requested semester's summary card when $semFilter is given).
function sendResults(array $tables, $summaryOnly = false, $overallOnly = false, $semFilter = '') {
    $sems = semesters($tables);
    $sharedDashboardMeta = [];
    foreach ($tables as $t) {
        if (!empty($t['dashboard_meta']) && is_array($t['dashboard_meta'])) {
            $sharedDashboardMeta = $t['dashboard_meta'];
            break;
        }
    }
    if (!$sems && empty($sharedDashboardMeta['sem_sgpas']) && empty($sharedDashboardMeta['cgpa'])) {
        say('No result records are currently available. Please try again later.');
        return;
    }

    $cleanFilter = stripCmdBrackets($semFilter);
    $roll = currentStudentRollFromContext();

    if ($cleanFilter !== '') {
        $wantTok = normalizeSemToken($cleanFilter);
        $matched = [];
        foreach ($sems as $sem) {
            if (semesterMatchesTarget($sem['label'], '', $cleanFilter)) {
                $matched[] = $sem;
            }
        }
        // Fallback: if no table label matched, check dashboard tab SGPA for that semester
        // (e.g. PBSC dashboard currently displays Sem 3 subjects table while Sem 1 & Sem 2 SGPAs are on the tabs)
        if (!$matched && ctype_digit($wantTok) && isset($sharedDashboardMeta['sem_sgpas'][$wantTok])) {
            $tabSgpa = (float)$sharedDashboardMeta['sem_sgpas'][$wantTok];
            $tabSt = $sharedDashboardMeta['sem_status'][$wantTok] ?? ['passed' => true, 'failed_count' => 0];
            $tabPassed = !empty($tabSt['passed']);
            $cgpaVal = (isset($sharedDashboardMeta['cgpa']) && (float)$sharedDashboardMeta['cgpa'] > 0)
                ? round((float)$sharedDashboardMeta['cgpa'], 2)
                : null;
            $tabSummary = [
                'label' => "Semester $wantTok",
                'percentage' => 0.0,
                'gpa4' => 0.0,
                'cgpa10' => $cgpaVal,
                'sgpa' => round($tabSgpa, 2),
                'display10' => round($tabSgpa, 2),
                'sgpa_source' => 'dashboard SGPA',
                'cgpa_source' => $cgpaVal !== null ? 'dashboard CGPA' : '',
                'is_single_semester' => true,
                'gpa_source' => 'dashboard SGPA',
                'total_obtained' => 0.0,
                'total_max' => 0.0,
                'total_credits' => 0.0,
                'inferred_max_count' => 0,
                'letter_grade' => $tabPassed ? cbcsLetterFromGp10($tabSgpa) : 'F',
                'standing' => $tabPassed
                    ? 'Semester Cleared (From ERP Dashboard)'
                    : (!empty($tabSt['failed_count']) ? ($tabSt['failed_count'] . ' Backlog(s) in Sem ' . $wantTok) : 'Backlog in Sem ' . $wantTok),
                'passed' => $tabPassed,
                'dashboard_meta' => $sharedDashboardMeta,
                'subjects' => [],
            ];
            say(formatResultSummaryMessage($tabSummary, $roll));
            sendResultSummaryCard($tabSummary, $roll);
            return;
        }
        if (!$matched) {
            $avail = [];
            $seenAvail = [];
            foreach ($sems as $sem) {
                $lbl = trim((string)($sem['label'] ?? ''));
                if ($lbl !== '' && !isset($seenAvail[strtolower($lbl)])) {
                    $seenAvail[strtolower($lbl)] = true;
                    $avail[] = '• ' . $lbl;
                }
            }
            foreach (array_keys($sharedDashboardMeta['sem_sgpas'] ?? []) as $sn) {
                $lbl = 'Semester ' . $sn;
                if (!isset($seenAvail[strtolower($lbl)])) {
                    $seenAvail[strtolower($lbl)] = true;
                    $avail[] = '• ' . $lbl;
                }
            }
            $msg = "No results found for '$cleanFilter'.";
            if ($avail) $msg .= "\n\nAvailable semesters:\n" . implode("\n", $avail);
            say($msg);
            return;
        }
        $sems = $matched;
        $summaryOnly = true;
    }

    if ($overallOnly) {
        $overall = computeOverallCumulativeSummary($sems);
        if ($overall !== null) {
            sendResultSummaryCard($overall, $roll);
        } else {
            say('Could not read overall SGPA/CGPA from the current ERP dashboard.');
        }
        return;
    }

    // Deduplicate identical semester labels and cap at real semesters (max 8) to prevent runaway image spam.
    $uniqueSems = [];
    $seenKeys = [];
    foreach ($sems as $sem) {
        $tok = normalizeSemToken((string)($sem['label'] ?? ''));
        $dedupKey = ctype_digit($tok) ? ('sem_' . $tok) : strtolower(trim((string)($sem['label'] ?? '')));
        if (isset($seenKeys[$dedupKey])) continue;
        $seenKeys[$dedupKey] = true;
        $uniqueSems[] = $sem;
        if (count($uniqueSems) >= 8) break;
    }
    $sems = $uniqueSems;

    if ($cleanFilter !== '' && count($sems) > 1) {
        $combined = computeOverallCumulativeSummary($sems);
        if ($combined !== null) {
            $combined['label'] = ctype_digit(normalizeSemToken($cleanFilter))
                ? 'Semester ' . normalizeSemToken($cleanFilter)
                : normalizeDisplaySemLabel($cleanFilter);
            say(formatResultSummaryMessage($combined, $roll));
            sendResultSummaryCard($combined, $roll);
            return;
        }
    }

    $lastSummary = null;
    foreach ($sems as $sem) {
        $dMeta = (isset($sem['dashboard_meta']) && is_array($sem['dashboard_meta'])) ? $sem['dashboard_meta'] : $sharedDashboardMeta;
        $summary = computeResultSummary($sem['cols'], $sem['rows'], $sem['label'], (string)($sem['meta_text'] ?? ''), true, $dMeta);
        if ($summary !== null) {
            if ($cleanFilter !== '') {
                say(formatResultSummaryMessage($summary, $roll));
            }
            sendResultSummaryCard($summary, $roll);
            $lastSummary = $summary;
        }
        if (!$summaryOnly) {
            if (canDraw()) {
                $rows = [];
                foreach ($sem['rows'] as $r) $rows[] = array_map(function ($v) { return cell($v); }, $r);
                sendCard('Result report', $sem['label'], $sem['cols'], $rows);
            } else {
                sendText("Result  {$sem['label']}", $sem['cols'], $sem['rows']);
            }
        }
    }

    if ($cleanFilter === '' && (count($sems) > 1 || count($sharedDashboardMeta['sem_sgpas'] ?? []) > 1)) {
        $overall = computeOverallCumulativeSummary($sems);
        if ($overall !== null) sendResultSummaryCard($overall, $roll);
    } elseif ($summaryOnly && $lastSummary === null) {
        say('Could not read Percentage and SGPA from the current ERP dashboard.');
    }
}

function sanitizeStudentName($name) {
    $s = html_entity_decode((string)$name, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace('/\s+/u', ' ', trim($s));
    if ($s === '') return '';

    // Strip unambiguously glued portal labels (e.g. "GRACEProgramme")
    $s = preg_replace('/(?:Programme|Program|Semester|Roll\s*No\.?|Reg\.?\s*No\.?|Hall\s*Ticket|HT\s*No\.?|Father(?:\'s)?\s*Name|Mother(?:\'s)?\s*Name|Date\s*of\s*Birth|Student\s*ID)\b.*$/iu', '', $s);
    // Strip trailing space-separated short label words (e.g. "SARVESH Course", "Name Sem")
    $s = preg_replace('/\s+(?:Course|Branch|Class|Section|Sem|Batch|DOB|Academic|Group|Year|Stream|Medium|College|University)\b.*$/iu', '', $s);
    $s = preg_replace('/\s+/u', ' ', trim($s, " \t\n\r\0\x0B:-|,;."));
    return strlen($s) >= 2 ? $s : '';
}

function extractStudentNameFromHtml($html) {
    if (!is_string($html) || trim($html) === '') return '';
    $labelRe = '/^\s*(?:student\s*name|candidate\s*name|name\s*of\s*the\s*(?:student|candidate)|name)\s*[:\-]?\s*$/iu';
    $inlineRe = '/(?:student\s*name|candidate\s*name|name\s*of\s*the\s*(?:student|candidate))\s*[:\-]\s*(.+)$/iu';

    libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($doc);
    foreach ($xp->query('//tr') as $tr) {
        $cells = $xp->query('./td|./th', $tr);
        if (!$cells || $cells->length === 0) continue;
        for ($i = 0; $i < $cells->length; $i++) {
            $txt = trim(preg_replace('/\s+/u', ' ', (string)$cells->item($i)->textContent));
            if ($txt === '') continue;
            if (preg_match($labelRe, $txt) && ($i + 1) < $cells->length) {
                $cand = sanitizeStudentName($cells->item($i + 1)->textContent);
                if ($cand !== '' && preg_match('/[A-Za-z]{2,}/', $cand) && !preg_match('/^2\d{4,8}[A-Z]$/i', $cand)) {
                    return $cand;
                }
            }
            if (preg_match($inlineRe, $txt, $m)) {
                $cand = sanitizeStudentName($m[1]);
                if ($cand !== '' && preg_match('/[A-Za-z]{2,}/', $cand)) return $cand;
            }
        }
    }

    // Fallback: insert spaces where HTML tags break words so adjacent cells never glue together.
    $spacedHtml = preg_replace('/<(?:br|\/td|\/th|\/div|\/p|\/tr|\/span|\/li|\/h[1-6]|\/label|\/strong|\/b)\b[^>]*>/i', ' | ', (string)$html);
    $plain = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$spacedHtml)));
    if (preg_match('/(?:student\s*name|candidate\s*name|name\s*of\s*the\s*(?:student|candidate))\s*[:\-]?\s*([A-Za-z][A-Za-z\s\.]{1,56}?)(?=\s*\||\s*(?:Programme|Program|Course|Branch|Class|Roll|Reg|Hall|Father|Mother|DOB|Batch|Semester|Year|Group)\b|$)/iu', $plain, $nm)) {
        return sanitizeStudentName($nm[1]);
    }
    return '';
}

// External Admin statement-of-marks portal scraper removed.
// All results strictly come from each student's real-time ERP dashboard (PAGES['Results']).

// Formats a crisp companion Telegram text message for a result summary card.
function formatResultSummaryMessage(array $summary, $roll = '', $studentName = '') {
    $pctStr = number_format((float)$summary['percentage'], 2) . '%';
    $sgpaVal = (isset($summary['sgpa']) && is_numeric($summary['sgpa']) && (float)$summary['sgpa'] > 0)
        ? (float)$summary['sgpa']
        : null;
    $cgpaVal = (isset($summary['cgpa10']) && is_numeric($summary['cgpa10']) && (float)$summary['cgpa10'] > 0)
        ? (float)$summary['cgpa10']
        : null;
    $statusText = !empty($summary['passed']) ? 'PASSED' : 'FAIL / BACKLOG';
    $header = "📢 EXAM RESULT" . ($roll !== '' ? " — $roll" : '');
    if ($studentName !== '') $header .= "\nStudent: $studentName";
    $lines = [
        $header,
        $summary['label'],
        '',
    ];
    if (!empty($summary['is_single_semester'])) {
        if ($sgpaVal !== null) $lines[] = 'SGPA (10.0 Scale): ' . number_format($sgpaVal, 2) . ' / 10.00';
        if ($cgpaVal !== null) $lines[] = 'CGPA (10.0 Scale): ' . number_format($cgpaVal, 2) . ' / 10.00';
    } else {
        if ($cgpaVal !== null) $lines[] = 'CGPA (10.0 Scale): ' . number_format($cgpaVal, 2) . ' / 10.00';
        if ($sgpaVal !== null) {
            $semTag = !empty($summary['latest_sem_label']) ? ($summary['latest_sem_label'] . ' ') : '';
            $lines[] = $semTag . 'SGPA (10.0 Scale): ' . number_format($sgpaVal, 2) . ' / 10.00';
        }
    }
    if ((float)$summary['percentage'] > 0) $lines[] = "Percentage: $pctStr";
    $lines[] = "Grade: {$summary['letter_grade']}";
    $lines[] = "Status: $statusText · {$summary['standing']}";
    $totalCr = (float)($summary['total_credits'] ?? 0);
    if ($totalCr > 0) {
        $lines[] = 'Credits: ' . rtrim(rtrim(number_format($totalCr, 1, '.', ''), '0'), '.');
    }
    if ($summary['total_max'] > 0) {
        $gotStr = rtrim(rtrim(number_format($summary['total_obtained'], 1, '.', ''), '0'), '.');
        $maxStr = rtrim(rtrim(number_format($summary['total_max'], 1, '.', ''), '0'), '.');
        $lines[] = "Marks: $gotStr / $maxStr";
    }
    return implode("\n", $lines);
}

// STRICTLY ADMIN-ONLY: Broadcasts ERP dashboard results for every active registered user
// using each user's saved ERP dashboard results snapshot (no external statement-of-marks portal).
// NEVER invoked automatically by cron, monitor, or background checks.
function adminSendResultsBroadcast($adminChat, $semQuery = '', $sendTelegramProgress = true) {
    global $CURRENT_CHAT, $CURRENT_CHATS, $CURRENT_COOKIE, $CURRENT_USER_DIR;
    $prevChat = $CURRENT_CHAT;
    $prevChats = $CURRENT_CHATS;
    $prevCookie = $CURRENT_COOKIE;
    $prevUserDir = $CURRENT_USER_DIR;

    $semQuery = trim(stripCmdBrackets((string)$semQuery));
    $semLabel = $semQuery !== '' ? strtoupper($semQuery) : 'LATEST SEMESTER';

    $groups = groupedChatUsers();
    $targets = [];
    $seenRolls = [];
    foreach ($groups as $hash => $chats) {
        $u = readJson(userFile($hash));
        $roll = normalizeRoll($u['roll'] ?? '');
        if ($roll === '' || isset($seenRolls[$roll])) continue;
        $seenRolls[$roll] = true;
        $targets[] = [
            'hash' => $hash,
            'roll' => $roll,
            'chats' => array_values(array_unique(array_map('strval', $chats))),
        ];
    }

    if ($sendTelegramProgress && $adminChat !== null) {
        $CURRENT_CHAT = $adminChat;
        $CURRENT_CHATS = null;
        if (!$targets) {
            say('No active registered student users found.');
        } else {
            say("Sending $semLabel results to " . count($targets) . " active user(s)...\nSource: ERP Dashboard snapshots");
        }
    }

    $sent = 0;
    $skipped = 0;
    $failed = 0;
    $details = [];

    try {
        foreach ($targets as $t) {
            $roll = $t['roll'];
            $chats = $t['chats'];
            try {
                $fetched = loadCachedStudentResultTables($roll);
                if (empty($fetched['ok']) || empty($fetched['tables'])) {
                    $skipped++;
                    $details[] = ['roll' => $roll, 'status' => 'skipped', 'reason' => $fetched['error'] ?? 'No ERP dashboard result snapshot'];
                    continue;
                }

                $sems = semesters($fetched['tables']);
                if (!$sems) {
                    $skipped++;
                    $details[] = ['roll' => $roll, 'status' => 'skipped', 'reason' => 'No parseable semester table'];
                    continue;
                }

                $selectedSems = $sems;
                if ($semQuery !== '' && count($sems) > 1) {
                    $matched = array_values(array_filter($sems, function ($s) use ($semQuery) {
                        return semesterMatchesTarget($s['label'] ?? '', '', $semQuery);
                    }));
                    if ($matched) $selectedSems = $matched;
                }

                $summaries = [];
                foreach ($selectedSems as $sem) {
                    $lbl = trim((string)($sem['label'] ?? ''));
                    if ($lbl === '' || $lbl === 'Result') $lbl = $semLabel;
                    $dMeta = (isset($sem['dashboard_meta']) && is_array($sem['dashboard_meta'])) ? $sem['dashboard_meta'] : [];
                    $sum = computeResultSummary($sem['cols'], $sem['rows'], $lbl, (string)($sem['meta_text'] ?? ''), true, $dMeta);
                    if ($sum !== null) $summaries[] = $sum;
                }

                if (!$summaries) {
                    $skipped++;
                    $details[] = ['roll' => $roll, 'status' => 'skipped', 'reason' => 'Could not parse dashboard SGPA/CGPA'];
                    continue;
                }

                // Route messages ONLY to this student's linked chats without mutating saved ERP cookies.
                $CURRENT_CHATS = $chats;
                $CURRENT_CHAT = $chats[0] ?? null;

                foreach ($summaries as $sum) {
                    say(formatResultSummaryMessage($sum, $roll, $fetched['student_name'] ?? ''));
                    sendResultSummaryCard($sum, $roll);
                }

                $sent++;
                $details[] = [
                    'roll' => $roll,
                    'status' => 'sent',
                    'percentage' => $summaries[0]['percentage'],
                    'sgpa' => $summaries[0]['sgpa'] ?? null,
                    'cgpa10' => $summaries[0]['cgpa10'],
                ];
                usleep(35000); // stay safely under Telegram broadcast rate limit
            } catch (Throwable $e) {
                $failed++;
                $details[] = ['roll' => $roll, 'status' => 'failed', 'reason' => $e->getMessage()];
                logBotError("send_result $roll", $e);
            }
        }
    } finally {
        $CURRENT_CHAT = $prevChat;
        $CURRENT_CHATS = $prevChats;
        $CURRENT_COOKIE = $prevCookie;
        $CURRENT_USER_DIR = $prevUserDir;
    }

    $report = [
        'ok' => true,
        'source' => 'ERP Dashboard snapshots',
        'sem' => $semLabel,
        'total_users' => count($targets),
        'sent' => $sent,
        'skipped' => $skipped,
        'failed' => $failed,
        'details' => $details,
    ];

    if ($sendTelegramProgress && $adminChat !== null && $targets) {
        $CURRENT_CHAT = $adminChat;
        $CURRENT_CHATS = null;
        $msg = "RESULT BROADCAST COMPLETE ($semLabel)\n"
            . "Active users: {$report['total_users']}\n"
            . "Sent: $sent | Skipped: $skipped | Failed: $failed";
        $issueLines = [];
        foreach ($details as $d) {
            if (($d['status'] ?? '') !== 'sent') {
                $issueLines[] = "- {$d['roll']}: " . ($d['reason'] ?? $d['status']);
            }
            if (count($issueLines) >= 12) break;
        }
        if ($issueLines) $msg .= "\n\nNotes:\n" . implode("\n", $issueLines);
        say($msg);
    }

    return $report;
}

// ---------- ADMIN-ONLY CLASS RESULT ANALYSIS (253301P–253366P) ----------
const DEFAULT_CLASS_ROLL_START = '253301P';
const DEFAULT_CLASS_ROLL_END = '253366P';
const MAX_ANALYZE_ROLL_RANGE = 200;

function safeTruncate($text, $maxLen) {
    $s = (string)$text;
    if ($maxLen <= 3) return $s;
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        return mb_strlen($s, 'UTF-8') > $maxLen ? mb_substr($s, 0, $maxLen - 3, 'UTF-8') . '...' : $s;
    }
    return strlen($s) > $maxLen ? substr($s, 0, $maxLen - 3) . '...' : $s;
}

function csvSafeCell($value) {
    $s = (string)$value;
    if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $s;
    }
    return $s;
}

function formatMarksValue($num) {
    $n = round((float)$num, 2);
    if (abs($n - round($n)) < 0.005) {
        return (string)(int)round($n);
    }
    return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
}

// Detects PBSC dashboard footer/summary rows such as:
//   "Totals → | 27.0 | 27.0 | 679.0 / 850 | 79.88%"
//   "SGPA | 9.04 | Cls: 6.61"
function isResultFooterRow(array $r) {
    if (isSummaryTotalRow($r)) return true;
    $cells = array_values(array_filter(array_map(function ($v) { return trim((string)$v); }, $r), function ($v) { return $v !== ''; }));
    if (!$cells) return true;
    $joined = implode(' ', $cells);
    if (preg_match('/^(?:grand\s*|sub\s*)?totals?\s*[:\-→⇒➜>]*$/iu', $cells[0])) return true;
    if (preg_match('/\b\d+(?:\.\d+)?\s*\/\s*(?:[2-9]\d{2}|1\d{3})\b/', str_replace(',', '', $joined))) return true;
    $hasCourseCode = (bool)preg_match('/\b2\d[A-Z]{3,6}[1-4][0-8]\d[A-Z]?\b/i', $joined);
    if (!$hasCourseCode && count($cells) <= 4 && preg_match('/\b(?:sgpa|cgpa|cls\s*:|class\s*avg)\b/i', $joined)) {
        return true;
    }
    if (!$hasCourseCode && preg_match('/\b(?:sgpa|cgpa|cumulative\s*gpa|overall\s*gpa)\s*[:=\-]?\s*\d/i', $joined)) {
        return true;
    }
    return false;
}

// Parses an explicit semester SGPA (e.g. "SGPA: 9.04", "SGPA | 8.7 | Cls: 6.61", "8.70 SGPA")
// while strictly stripping out "Cls Avg SGPA", "Cls: 6.61", and cumulative "CGPA" values.
// Also guards against multi-semester tab bars like "Sem 1 Clear 9.17 SGPA | Sem 2 2 F 7.59 SGPA | Sem 3 Clear 8.7 SGPA":
// if $targetSem is given (e.g. '3'), extracts THAT semester's SGPA; otherwise refuses ambiguous multi-sem text.
function parseExplicitSemSgpaFromText($text, $targetSem = '') {
    $clean = trim(str_replace("\xc2\xa0", ' ', (string)$text));
    if ($clean === '') return null;

    // 0. Check for semester-tagged SGPA entries (e.g. tab bar "Sem 1 Clear 9.17 SGPA | Sem 2 2 F 7.59 SGPA | Sem 3 Clear 8.7 SGPA")
    $tagged = [];
    if (preg_match_all('/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*([1-8]|viii|vii|vi|iv|v|iii|ii|i)\b[^|\r\n]{0,32}?\b(\d+(?:\.\d+)?)\s*(?:sgpa|semester\s*gpa)\b/i', $clean, $tm, PREG_SET_ORDER)) {
        foreach ($tm as $hit) {
            $tok = normalizeSemToken($hit[1]);
            $val = (float)$hit[2];
            if (ctype_digit($tok) && $val > 0.0 && $val <= 10.0) {
                $tagged[$tok] = round($val, 2);
            }
        }
    }
    if (preg_match_all('/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*([1-8]|viii|vii|vi|iv|v|iii|ii|i)\b[^|\r\n]{0,32}?\b(?:sgpa|semester\s*gpa)\s*[:=\-]?\s*(\d+(?:\.\d+)?)(?!\s*\/)\b/i', $clean, $tm2, PREG_SET_ORDER)) {
        foreach ($tm2 as $hit) {
            $tok = normalizeSemToken($hit[1]);
            $val = (float)$hit[2];
            if (ctype_digit($tok) && $val > 0.0 && $val <= 10.0 && !isset($tagged[$tok])) {
                $tagged[$tok] = round($val, 2);
            }
        }
    }
    if ($tagged) {
        if ($targetSem !== '' && ctype_digit((string)$targetSem) && isset($tagged[(string)$targetSem])) {
            return $tagged[(string)$targetSem];
        }
        if (count($tagged) >= 2) {
            return null; // refuse to guess Sem 1 SGPA when multiple semesters appear in tab bar
        }
        if ($targetSem === '') {
            return reset($tagged);
        }
    }

    // 1. Strip "label + number" forms FIRST when followed by an actual score (never a rank fraction like "2 / 66").
    //    This handles "CGPA: 8.97", "CGPA 8.01", "Cls: 6.61", and "Class Average SGPA: 6.61"
    //    without letting "8.97 CGPA | 2 / 66 Rank" or "SGPA: 7.45  CGPA: 8.01" corrupt adjacent numbers.
    $clean = preg_replace('/\b(?:cls\.?|class)\s*(?:avg\.?|average)?\s*(?:sgpa|gpa)?\s*[:=\-]?\s*\d+(?:\.\d+)?(?!\s*\/)\b/i', ' ', $clean);
    $clean = preg_replace('/\b(?:cgpa|cumulative\s*gpa|overall\s*gpa)\s*[:=\-]?\s*\d+(?:\.\d+)?(?!\s*\/)\b/i', ' ', $clean);
    // 2. Then strip "number + label" forms (e.g. "8.97 CGPA", "6.61 Cls Avg SGPA").
    $clean = preg_replace('/\b\d+(?:\.\d+)?\s*(?:cls\.?|class)\s*(?:avg\.?|average)?\s*(?:sgpa|gpa)?\b/i', ' ', $clean);
    $clean = preg_replace('/\b\d+(?:\.\d+)?\s*(?:cgpa|cumulative\s*gpa|overall\s*gpa)\b/i', ' ', $clean);

    // 3. Prefer same-cell matches first (never crosses a "|" cell divider):
    //    e.g. "9.04 SGPA", "8.70 SGPA", "SGPA: 9.04"
    $cells = preg_split('/\s*[|\r\n\t]+\s*/', $clean);
    foreach ($cells as $cell) {
        $cell = trim($cell);
        if ($cell === '') continue;
        if (preg_match('/\b(?:sgpa|semester\s*gpa)\s*[:=\-]?\s*(\d+(?:\.\d+)?)(?!\s*\/)\b/i', $cell, $m)) {
            $v = (float)$m[1];
            if ($v > 0.0 && $v <= 10.0) return round($v, 2);
        }
        if (preg_match('/\b(\d+(?:\.\d+)?)\s*(?:sgpa|semester\s*gpa)\b/i', $cell, $m2)) {
            $v = (float)$m2[1];
            if ($v > 0.0 && $v <= 10.0) return round($v, 2);
        }
    }

    // 4. Fallback for two-cell footer rows like "SGPA | 8.7 | Cls: 6.61"
    $flat = trim(preg_replace('/\s*[|\r\n\t]+\s*/', ' | ', $clean));
    if (preg_match('/\b(?:sgpa|semester\s*gpa)\s*(?:\||[:=\-])?\s*(\d+(?:\.\d+)?)(?!\s*\/)\b/i', $flat, $m3)) {
        $v = (float)$m3[1];
        if ($v > 0.0 && $v <= 10.0) return round($v, 2);
    }
    return null;
}

// Detects PBSC Siddhartha College's shifted display grade-point table:
//   Display: O=10, A+=9, A=8, B+=7, B=6, C=5, D/P=4, F=0
//   Official Dashboard SGPA uses standard CBCS: O=10, A+=10, A=9, B+=8, B=7, C=6, D/P=5, F=0
// Checks actual (GRADE, GP) evidence in the table before shifting.
function isPbscShiftedGradeScale(array $rows, $gpCol, $grCol) {
    $shiftedMap = ['A+' => 9.0, 'A' => 8.0, 'B+' => 7.0, 'B' => 6.0, 'C' => 5.0, 'D' => 4.0];
    $standardMap = ['A+' => 10.0, 'A' => 9.0, 'B+' => 8.0, 'B' => 7.0, 'C' => 6.0, 'D' => 5.0];
    $shiftedHits = 0;
    $standardHits = 0;
    if ($gpCol !== null && $grCol !== null) {
        foreach ($rows as $r) {
            if (isResultFooterRow($r)) continue;
            $gr = strtoupper(preg_replace('/\s+/', '', trim((string)($r[$grCol] ?? ''))));
            $gp = parseResultNum($r[$gpCol] ?? '');
            if ($gr === '' || $gp === null) continue;
            if (isset($shiftedMap[$gr]) && abs($gp - $shiftedMap[$gr]) < 0.01) $shiftedHits++;
            if (isset($standardMap[$gr]) && abs($gp - $standardMap[$gr]) < 0.01) $standardHits++;
        }
        // Check actual (GRADE, GP) evidence FIRST so we never double-shift an already-standard table
        if ($standardHits > 0 && $shiftedHits === 0) return false;
        if ($shiftedHits > 0 && $standardHits === 0) return true;
    }
    return false;
}

function pbscOfficialGp10($gpVal, $letter = '', $rowFailed = false) {
    if ($rowFailed) return 0.0;
    $gr = strtoupper(preg_replace('/\s+/', '', trim((string)$letter)));
    if ($gr !== '' && preg_match('/^(?:F|AB|ABSENT|FAIL|RA|W|WH)$/', $gr)) return 0.0;
    $gradeMap = [
        'O'  => 10.0,
        'S'  => 10.0,
        'A+' => 10.0,
        'A'  => 9.0,
        'B+' => 8.0,
        'B'  => 7.0,
        'C'  => 6.0,
        'D'  => 5.0,
        'P'  => 5.0,
        'E'  => 5.0,
    ];
    if ($gpVal !== null) {
        $g = (float)$gpVal;
        if ($g <= 0.0) return 0.0;
        return min(10.0, $g + 1.0);
    }
    if (isset($gradeMap[$gr])) return $gradeMap[$gr];
    return null;
}

// Extracts ONE semester's official SGPA (10-point scale) matching the PBSC dashboard:
//   # | SUBJECT | T/P | CR | CR EARNED | IAT | SEE | TOTAL | CLS AVG | GRADE | GP | RESULT
//   Footer: "SGPA | 8.7 | Cls: 6.61" (or "9.04 SGPA" KPI above table)
// Priority 1: Explicit portal SGPA (excluding Cls Avg & CGPA).
// Priority 2: PBSC official CBCS formula Σ(CR × min(10, GP+1)) / Σ(CR) when using shifted display GP/GRADE
//             (fixes 253302P 7.68/7.74 -> 8.70 and 253308P 8.04/8.07 -> 9.04 across the whole class!).
function extractClassSemSgpa(array $cols, array $rows, $metaText = '', $allowSummaryFooter = true, $targetSem = '') {
    $crCol = find($cols, '/^(?:registered\s*|course\s*|sub(?:ject)?\s*)?credits?$|^\s*cr\.?\s*$/i', '/earned|point|\bcp\b|cls|avg/i');
    if ($crCol === null) {
        $crCol = find($cols, '/\bcredits?\b|\bcr\.?\b/i', '/earned|point|\bcp\b|cls|avg/i');
    }
    if ($crCol === null) {
        $crCol = find($cols, '/\bcredits?\b|\bcr\.?\b/i', '/point|\bcp\b|cls|avg/i');
    }

    $gpCol = find($cols, '/^\s*(?:grade\s*(?:point|pt)s?|\bg\.?\s*p\.?\b|\bg\.?pts?\b)\s*$/i', '/credit\s*point|\bcp\b|\bcr\s*[x*]\s*gp\b|\bsgpa\b|\bcgpa\b|\bgpa\b|cls|avg/i');
    if ($gpCol === null) {
        $gpCol = find($cols, '/grade\s*(?:point|pt)s?|\bg\.?\s*p\.?\b|\bg\.?pts?\b/i', '/credit\s*point|\bcp\b|\bcr\s*[x*]\s*gp\b|\bsgpa\b|\bcgpa\b|\bgpa\b|cls|avg/i');
    }
    $grCol = find($cols, '/^\s*(?:final\s*|letter\s*|subject\s*)?(?:grade|gr\.?|grades)\s*$/i', '/point|\bgp\b|\bsgpa\b|\bcgpa\b|\bgpa\b|cls|avg/i');
    $stCol = find($cols, '/result|status|remarks/i');
    $usePbscOfficial = isPbscShiftedGradeScale($rows, $gpCol, $grCol);

    $explicitSgpa = null;
    if ($metaText !== '') {
        if ($allowSummaryFooter) {
            $explicitSgpa = parseExplicitSemSgpaFromText($metaText, $targetSem);
        } elseif ($targetSem !== '' && ctype_digit((string)$targetSem)) {
            // Even for filtered/mixed tables, accept an explicit semester-tagged SGPA matching $targetSem
            if (preg_match('/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*' . preg_quote((string)$targetSem, '/') . '\b/i', $metaText)) {
                $explicitSgpa = parseExplicitSemSgpaFromText($metaText, $targetSem);
            }
        }
    }

    $weightedGp = 0.0;
    $weightSum = 0.0;
    $totalRegisteredCredits = 0.0;
    $gpRowsUsed = 0;
    $hasRealCredits = ($crCol !== null);

    foreach ($rows as $r) {
        $rowJoined = trim(implode(' ', array_map('strval', $r)));
        if ($rowJoined === '') continue;

        if (isResultFooterRow($r)) {
            if ($allowSummaryFooter && $explicitSgpa === null) {
                $sv = parseExplicitSemSgpaFromText(implode(' | ', array_map('strval', $r)), $targetSem);
                if ($sv !== null) $explicitSgpa = $sv;
            }
            continue;
        }

        // Skip single-cell semester banner rows
        $nonEmpty = array_values(array_filter($r, function ($v) { return trim((string)$v) !== ''; }));
        if (count($nonEmpty) === 1 && preg_match('/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*(?:[1-8]|viii|vii|vi|iv|v|iii|ii|i)\b/i', $nonEmpty[0])) {
            continue;
        }

        $crVal = ($crCol !== null && isset($r[$crCol])) ? parseResultNum($r[$crCol]) : null;
        $credits = ($crVal !== null && $crVal > 0) ? (float)$crVal : 1.0;
        if ($crVal !== null && $crVal > 0) $totalRegisteredCredits += (float)$crVal;

        $letter = ($grCol !== null && isset($r[$grCol])) ? strtoupper(trim((string)$r[$grCol])) : '';
        if ($letter === '-' || $letter === '--') $letter = '';
        $stVal = ($stCol !== null && isset($r[$stCol])) ? trim((string)$r[$stCol]) : '';
        $rowFailed = ($letter !== '' && preg_match('/^(?:f|ab|absent|fail|ra|w|wh)$/i', $letter))
            || ($stVal !== '' && preg_match('/\b(fail|failed|absent|ab|ra|reappear|backlog)\b|^\s*f\s*$/i', $stVal));

        $gpVal = null;
        if ($gpCol !== null && isset($r[$gpCol])) {
            $rawGp = trim(str_replace(',', '', (string)$r[$gpCol]));
            if ($rawGp !== '' && preg_match('/^(?:ab|absent|f|fail|ra)$/i', $rawGp)) {
                $gpVal = 0.0;
                $rowFailed = true;
            } else {
                $parsedGp = parseResultNum($rawGp);
                if ($parsedGp !== null && $parsedGp >= 0.0 && $parsedGp <= 10.0) {
                    $gpVal = (float)$parsedGp;
                }
            }
        }
        if ($gpVal === null && $letter !== '') {
            $gm = gradeToMetrics($letter);
            if ($gm !== null && $gm[0] !== null) {
                $gpVal = (float)$gm[0];
            }
        }

        if ($usePbscOfficial && ($gpVal !== null || $letter !== '')) {
            $gpVal = pbscOfficialGp10($gpVal, $letter, $rowFailed);
        } elseif ($rowFailed && $gpVal !== null) {
            $gpVal = 0.0;
        }

        if ($gpVal !== null) {
            $weightedGp += $gpVal * $credits;
            $weightSum += $credits;
            $gpRowsUsed++;
        }
    }

    $computedSgpa = ($weightSum > 0.0) ? round($weightedGp / $weightSum, 2) : null;
    $sgpa = 0.0;
    $source = 'not found';
    $warning = '';

    if ($explicitSgpa !== null && $explicitSgpa > 0.0) {
        $sgpa = $explicitSgpa;
        if ($computedSgpa !== null && abs($explicitSgpa - $computedSgpa) <= 0.05) {
            $source = 'portal SGPA (verified)';
        } else {
            $source = 'portal SGPA';
        }
    } elseif ($computedSgpa !== null && $computedSgpa >= 0.0 && $gpRowsUsed > 0) {
        $sgpa = $computedSgpa;
        if ($usePbscOfficial) {
            $source = $hasRealCredits ? 'PBSC CBCS Σ(CR×GP)/ΣCR' : 'PBSC CBCS GP avg';
        } else {
            $source = $hasRealCredits ? 'Σ(CR×GP)/ΣCR' : 'GP avg';
            $warning = 'Portal SGPA footer missing — used computed fallback';
        }
    } else {
        $warning = 'No SGPA or GP column detected';
    }

    return [
        'sgpa' => round(max(0.0, min(10.0, $sgpa)), 2),
        'credits' => round($totalRegisteredCredits, 1),
        'sgpa_source' => $source,
        'sgpa_warning' => $warning,
        'gp_rows' => $gpRowsUsed,
    ];
}

function parseAnalyzeRollRange($startRoll = DEFAULT_CLASS_ROLL_START, $endRoll = DEFAULT_CLASS_ROLL_END) {
    $start = normalizeRoll(stripCmdBrackets($startRoll));
    $end = normalizeRoll(stripCmdBrackets($endRoll));
    if ($start === '') $start = DEFAULT_CLASS_ROLL_START;
    if ($end === '') $end = DEFAULT_CLASS_ROLL_END;

    if (!preg_match('/^([A-Z0-9]*?)(\d+)([A-Z]*)$/', $start, $ms) ||
        !preg_match('/^([A-Z0-9]*?)(\d+)([A-Z]*)$/', $end, $me)) {
        throw new InvalidArgumentException("Invalid roll range: $start to $end.\nExample: /admin analyze sem3 253301P 253366P");
    }
    if ($ms[1] !== $me[1] || $ms[3] !== $me[3]) {
        throw new InvalidArgumentException("Start and end roll numbers must share the same prefix/suffix (e.g. 253301P to 253366P).");
    }

    $prefix = $ms[1];
    $suffix = $ms[3];
    $a = (int)$ms[2];
    $b = (int)$me[2];
    if ($a > $b) {
        $tmp = $a; $a = $b; $b = $tmp;
        $tmpS = $start; $start = $end; $end = $tmpS;
    }
    $count = ($b - $a) + 1;
    if ($count <= 0 || $count > MAX_ANALYZE_ROLL_RANGE) {
        throw new InvalidArgumentException("Roll range must contain between 1 and " . MAX_ANALYZE_ROLL_RANGE . " students (requested: $count).");
    }

    $padLen = max(strlen($ms[2]), strlen($me[2]));
    $rolls = [];
    for ($n = $a; $n <= $b; $n++) {
        $rolls[] = $prefix . str_pad((string)$n, $padLen, '0', STR_PAD_LEFT) . $suffix;
    }
    return [
        'start' => $rolls[0],
        'end' => $rolls[count($rolls) - 1],
        'rolls' => $rolls,
    ];
}

function parseAdminAnalyzeArgs($rawArg) {
    $tokens = preg_split('/\s+/', trim((string)$rawArg)) ?: [];
    $semQuery = '';
    $mode = 'cache'; // ERP dashboard snapshots only (external statement-of-marks portal removed)
    $forceRefresh = false;
    $rollTokens = [];

    foreach ($tokens as $tok) {
        $clean = stripCmdBrackets($tok);
        if ($clean === '') continue;
        $low = strtolower($clean);
        if (in_array($low, ['cache', '--cache', 'cached', 'local', 'saved', 'registered', 'portal', '--portal', 'live', '--live'], true)) {
            $mode = 'cache';
            continue;
        }
        if (in_array($low, ['refresh', '--refresh', 'fresh', '--fresh', 'force', '--force', 'nocache', '--nocache'], true)) {
            $forceRefresh = true;
            continue;
        }
        if (preg_match('/^2[0-9]{4,8}[A-Z]$/i', $clean)) {
            $rollTokens[] = normalizeRoll($clean);
            continue;
        }
        if ($semQuery === '') {
            $semQuery = $clean;
        } else {
            $semQuery .= ' ' . $clean;
        }
    }

    $startRoll = $rollTokens[0] ?? DEFAULT_CLASS_ROLL_START;
    $endRoll = $rollTokens[1] ?? (count($rollTokens) === 1 ? $rollTokens[0] : DEFAULT_CLASS_ROLL_END);
    $range = parseAnalyzeRollRange($startRoll, $endRoll);

    return [
        'sem_query' => trim($semQuery),
        'mode' => $mode,
        'refresh' => $forceRefresh,
        'start_roll' => $range['start'],
        'end_roll' => $range['end'],
        'rolls' => $range['rolls'],
    ];
}

// Loads saved local Results tables for an already-registered consenting bot user (zero external requests).
function loadCachedStudentResultTables($roll) {
    $acct = findRegisteredAccountByRoll($roll);
    if (!$acct) {
        return ['ok' => false, 'error' => 'Not registered in bot', 'tables' => [], 'student_name' => '', 'source' => 'cache'];
    }
    $dir = studentDir($acct['hash']);
    $snap = readJson("$dir/snapshot.json");
    $resTables = is_array($snap['Results'] ?? null) ? $snap['Results'] : [];
    if (!$resTables) {
        $pages = botPages();
        $resUrl = (string)($pages['Results'] ?? '');
        if ($resUrl !== '') {
            $cacheFile = $dir . '/cache_' . hash('sha256', $resUrl) . '.json';
            $cached = readJson($cacheFile);
            if (is_array($cached) && $cached) $resTables = $cached;
        }
    }
    if (!$resTables) {
        return ['ok' => false, 'error' => 'No cached result snapshot', 'tables' => [], 'student_name' => '', 'source' => 'cache'];
    }
    $studentName = trim((string)($acct['user']['telegram_name'] ?? ''));
    if ($studentName === '(not provided)' || $studentName === '(not captured)' || $studentName === 'Unknown') {
        $studentName = '';
    }
    return ['ok' => true, 'error' => '', 'tables' => $resTables, 'student_name' => $studentName, 'source' => 'cache'];
}

// Detects semester digit (1..8) from PBSC Siddhartha College course codes
// e.g. 25STMIL231 -> '3', 25ANMAL232 -> '3', 25ANMAP233 -> '3', 25STMIL241 -> '4'.
// Note: year-level courses like 25ENLAL201, 25ANVAL201, 25MASEL201, 25MASEL202 have '0' in the sem digit!
function detectSemFromCourseCode($text) {
    if (preg_match('/\b2\d[A-Z]{3,6}[1-4]([1-8])\d[A-Z]?\b/i', (string)$text, $m)) {
        return (string)$m[1];
    }
    return '';
}

// Detects academic year (1..4) from PBSC course codes (Year 2 = Sem 3/4, so 25ENLAL201 -> 2).
function detectYearFromCourseCode($text) {
    if (preg_match('/\b2\d[A-Z]{3,6}([1-4])[0-8]\d[A-Z]?\b/i', (string)$text, $m)) {
        return (int)$m[1];
    }
    return 0;
}

// Extracts ONE semester's Marks (out of 850), Percentage, and exact list of failed subjects.
function extractClassAnalysisSummaryFromTables(array $tables, $semQuery = '') {
    $sems = semesters($tables);
    if (!$sems) {
        return ['ok' => false, 'error' => 'No parseable semester tables'];
    }

    $cleanFilter = stripCmdBrackets($semQuery);
    $wantTok = $cleanFilter !== '' ? normalizeSemToken($cleanFilter) : '';
    $wantYear = (ctype_digit($wantTok) && (int)$wantTok >= 1 && (int)$wantTok <= 8) ? (int)ceil(((int)$wantTok) / 2) : 0;
    $inlineSemRe = '/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*(?:[1-8](?:st|nd|rd|th)?|viii|vii|vi|iv|v|iii|ii|i)\b|\b(?:[1-8](?:st|nd|rd|th)|viii|vii|vi|iv|v|iii|ii|i)[\s\-_.:]*(?:sem(?:i|e)?ster|sem)\b/i';
    $selected = [];

    if ($cleanFilter !== '') {
        foreach ($sems as $sem) {
            if (semesterMatchesTarget($sem['label'] ?? '', '', $cleanFilter)) {
                $sem['_rows_filtered'] = false;
                $selected[] = $sem;
            }
        }
        // Fallback 1: inline semester label inside rows when multiple semesters share one table
        if (!$selected && ctype_digit($wantTok)) {
            foreach ($sems as $sem) {
                $filteredRows = [];
                foreach ($sem['rows'] as $r) {
                    if (isResultFooterRow($r)) continue;
                    $rowStr = implode(' ', $r);
                    if (preg_match($inlineSemRe, $rowStr, $im) && normalizeSemToken($im[0]) === $wantTok) {
                        $filteredRows[] = $r;
                    }
                }
                if ($filteredRows) {
                    $selected[] = [
                        'label' => "Semester $wantTok",
                        'cols' => $sem['cols'],
                        'rows' => $filteredRows,
                        'meta_text' => '',
                        '_rows_filtered' => true,
                    ];
                }
            }
        }
        // Fallback 2: split by PBSC course-code semester digit (e.g. 25ANMAL231 -> Sem 3),
        // ALSO keeping year-level "0"-digit courses (25ENLAL201, 25ANVAL201, 25MASEL201/202)
        // when no OTHER semester from the same academic year is mixed in the table!
        if (!$selected && ctype_digit($wantTok)) {
            foreach ($sems as $sem) {
                $codeMatches = [];
                $sameYearZeroRows = [];
                $otherSemCount = 0;
                $otherSameYearSemCount = 0;
                foreach ($sem['rows'] as $r) {
                    if (isResultFooterRow($r)) continue;
                    $rowStr = implode(' ', $r);
                    $codeSem = detectSemFromCourseCode($rowStr);
                    $codeYear = detectYearFromCourseCode($rowStr);
                    if ($codeSem === $wantTok) {
                        $codeMatches[] = $r;
                    } elseif ($codeSem !== '') {
                        $otherSemCount++;
                        if ($wantYear > 0 && $codeYear === $wantYear) $otherSameYearSemCount++;
                    } elseif ($wantYear > 0 && $codeYear === $wantYear) {
                        $sameYearZeroRows[] = $r;
                    }
                }
                if ($codeMatches && count($codeMatches) >= 2) {
                    $combinedRows = $sem['rows'];
                    $didFilter = false;
                    if ($otherSemCount > 0) {
                        $combinedRows = ($otherSameYearSemCount === 0 && $sameYearZeroRows)
                            ? array_merge($codeMatches, $sameYearZeroRows)
                            : $codeMatches;
                        $didFilter = true;
                    }
                    $selected[] = [
                        'label' => "Semester $wantTok",
                        'cols' => $sem['cols'],
                        'rows' => $combinedRows,
                        'meta_text' => $didFilter ? '' : (string)($sem['meta_text'] ?? ''),
                        '_rows_filtered' => $didFilter,
                    ];
                }
            }
        }
        if (!$selected) {
            return ['ok' => false, 'error' => "No '$cleanFilter' table found"];
        }
        // Strict row isolation: drop ANY stray row explicitly belonging to another semester (inline label OR non-zero course code).
        if (ctype_digit($wantTok)) {
            foreach ($selected as &$mSem) {
                $keptRows = [];
                $droppedOther = false;
                foreach ($mSem['rows'] as $r) {
                    $rowStr = implode(' ', $r);
                    $skipRow = false;
                    if (!isResultFooterRow($r)) {
                        if (preg_match($inlineSemRe, $rowStr, $im)) {
                            $rt = normalizeSemToken($im[0]);
                            if (ctype_digit($rt) && $rt !== $wantTok) $skipRow = true;
                        }
                        if (!$skipRow) {
                            $codeSem = detectSemFromCourseCode($rowStr);
                            if ($codeSem !== '' && $codeSem !== $wantTok) $skipRow = true;
                        }
                    }
                    if ($skipRow) {
                        $droppedOther = true;
                        continue;
                    }
                    $keptRows[] = $r;
                }
                if ($droppedOther) {
                    $mSem['rows'] = $keptRows;
                    $mSem['meta_text'] = ''; // do not inherit cumulative/mixed-table footer
                    $mSem['_rows_filtered'] = true;
                }
            }
            unset($mSem);
            $selected = array_values(array_filter($selected, function ($s) { return !empty($s['rows']); }));
            if (!$selected) {
                return ['ok' => false, 'error' => "No Semester $wantTok subject rows found"];
            }
        }
    } else {
        // When no semester filter is provided, split any mixed table by course-code semester digit first
        // so we NEVER accidentally sum Sem 1 + Sem 2 + Sem 3 together.
        $codeBuckets = [];
        foreach ($sems as $sem) {
            $byCode = [];
            $zeroByYear = [];
            foreach ($sem['rows'] as $r) {
                if (isResultFooterRow($r)) continue;
                $rowStr = implode(' ', $r);
                $cs = detectSemFromCourseCode($rowStr);
                if ($cs !== '') {
                    $byCode[$cs][] = $r;
                } else {
                    $cy = detectYearFromCourseCode($rowStr);
                    if ($cy > 0) $zeroByYear[$cy][] = $r;
                }
            }
            if (count($byCode) >= 2) {
                foreach ($byCode as $cs => $bucketRows) {
                    $yr = (int)ceil(((int)$cs) / 2);
                    // Attach year-level 20x/10x courses if only one sem of that year exists in this table
                    $otherSemSameYear = 0;
                    foreach (array_keys($byCode) as $otherCs) {
                        if ($otherCs !== $cs && (int)ceil(((int)$otherCs) / 2) === $yr) $otherSemSameYear++;
                    }
                    if ($otherSemSameYear === 0 && !empty($zeroByYear[$yr])) {
                        $bucketRows = array_merge($bucketRows, $zeroByYear[$yr]);
                    }
                    $codeBuckets[] = [
                        'label' => "Semester $cs",
                        'cols' => $sem['cols'],
                        'rows' => $bucketRows,
                        'meta_text' => '',
                        '_rows_filtered' => true,
                    ];
                }
            } else {
                $sem['_rows_filtered'] = false;
                $codeBuckets[] = $sem;
            }
        }
        $latest = $codeBuckets[count($codeBuckets) - 1];
        $bestNum = -1;
        foreach ($codeBuckets as $sem) {
            $tok = normalizeSemToken($sem['label'] ?? '');
            if (ctype_digit($tok) && (int)$tok >= $bestNum) {
                $bestNum = (int)$tok;
                $latest = $sem;
            }
        }
        $selected = [$latest];
    }

    // Pick the table with the richest graded subject rows if multiple tables matched the same semester
    // (ignores empty or ungraded "Sem 3 Current" tabs when "Sem 3 Clear" has 11 graded subjects!)
    $chosen = $selected[0];
    if (count($selected) > 1) {
        $bestScore = -1;
        foreach ($selected as $sem) {
            $cnt = 0;
            $hasSgpa = parseExplicitSemSgpaFromText((string)($sem['meta_text'] ?? ''), $wantTok) !== null;
            foreach ($sem['rows'] as $r) {
                if (!isResultFooterRow($r)) {
                    $cnt++;
                } elseif (!$hasSgpa && parseExplicitSemSgpaFromText(implode(' | ', array_map('strval', $r)), $wantTok) !== null) {
                    $hasSgpa = true;
                }
            }
            $score = $cnt + ($hasSgpa ? 100 : 0);
            if ($score > $bestScore) {
                $bestScore = $score;
                $chosen = $sem;
            }
        }
    }

    $cols = $chosen['cols'] ?? [];
    $rows = $chosen['rows'] ?? [];
    $lbl = trim((string)($chosen['label'] ?? ''));
    if ($lbl === '' || $lbl === 'Result') {
        $lbl = $cleanFilter !== '' ? normalizeDisplaySemLabel($cleanFilter) : 'Latest Semester';
    }
    $chosenSemTok = $wantTok !== '' ? $wantTok : normalizeSemToken($lbl);
    if (!ctype_digit($chosenSemTok)) $chosenSemTok = '';
    $allowSummaryFooter = empty($chosen['_rows_filtered']);
    $sgpaInfo = extractClassSemSgpa($cols, $rows, (string)($chosen['meta_text'] ?? ''), $allowSummaryFooter, $chosenSemTok);

    // Collect failed subjects for THIS semester only — never treat "0 Failed" or other-sem "2 Backlogs" as failures!
    $failedByKey = [];
    $explicitOverallFail = false;
    $nameIdx = find($cols, '/subject|course|paper|title|name/i', '/code|max|marks|grade|credit|result|status|sgpa|cgpa|gpa|%|sem(?:i|e)?ster/i');
    if ($nameIdx === null) $nameIdx = find($cols, '/code/i');
    $codeIdx = find($cols, '/code/i');
    $grCol = find($cols, '/^\s*(?:final\s*|letter\s*|subject\s*)?(?:grade|gr\.?|grades)\s*$/i', '/point|\bgp\b|\bsgpa\b|\bcgpa\b|\bgpa\b|cls|avg/i');
    $gpCol = find($cols, '/^\s*(?:grade\s*(?:point|pt)s?|\bg\.?\s*p\.?\b|\bg\.?pts?\b)\s*$/i', '/credit\s*point|\bcp\b|\bcr\s*[x*]\s*gp\b|\bsgpa\b|\bcgpa\b|\bgpa\b|cls|avg/i');
    $stCol = find($cols, '/result|status|remarks/i');
    $subjectCount = 0;

    $addFailed = function ($rawCode, $rawName, $grTag) use (&$failedByKey) {
        $code = trim((string)$rawCode);
        $name = trim(preg_replace('/\s+/', ' ', (string)$rawName));
        if ($code === '' && preg_match('/\b(2\d[A-Z]{3,6}[1-4][0-8]\d[A-Z]?)\b/i', $name, $cm)) {
            $code = strtoupper($cm[1]);
        }
        $key = $code !== '' ? strtoupper($code) : strtolower(preg_replace('/[^a-z0-9]+/i', '', $name));
        if ($key === '') $key = 'subject_' . count($failedByKey);
        if (isset($failedByKey[$key])) return;
        $tag = ($code !== '' && $name !== '' && stripos($name, $code) === false)
            ? "$code $name"
            : ($name !== '' ? $name : ($code !== '' ? $code : 'Subject'));
        $tag = safeTruncate($tag, 36);
        $g = trim((string)$grTag);
        if ($g === '' || $g === '-' || $g === '--') $g = 'F';
        $failedByKey[$key] = "$tag ($g)";
    };

    // Only check explicit overall-fail text when footer does NOT say "0 Failed" or "All subjects cleared"
    $checkFooterFail = function ($txt) use (&$explicitOverallFail) {
        $s = trim((string)$txt);
        if ($s === '') return;
        if (preg_match('/\ball\s*subjects?\s*cleared\b/i', $s)) return;
        if (preg_match('/\b(?:0|zero|no)\s*fail(?:ed|ures?)?\b/i', $s)) return;
        if (preg_match('/\b[1-9]\d*\s*fail(?:ed|ures?)?\b/i', $s)
            || preg_match('/\b(?:result|status)\s*[:=\-]\s*(?:fail|failed|detained)\b/i', $s)
            || preg_match('/\bpromoted\s*with\s*backlog\b/i', $s)) {
            $explicitOverallFail = true;
        }
    };

    foreach ($rows as $r) {
        $rowJoined = trim(implode(' ', array_map('strval', $r)));
        if ($rowJoined === '') continue;
        if (isResultFooterRow($r)) {
            if ($allowSummaryFooter) $checkFooterFail($rowJoined);
            continue;
        }
        $nonEmpty = array_values(array_filter($r, function ($v) { return trim((string)$v) !== ''; }));
        if (count($nonEmpty) === 1 && preg_match('/\b(?:sem(?:i|e)?ster|sem)[\s\-_.:]*(?:[1-8]|viii|vii|vi|iv|v|iii|ii|i)\b/i', $nonEmpty[0])) {
            continue;
        }

        $subjectCount++;
        $letter = $grCol !== null ? strtoupper(trim((string)($r[$grCol] ?? ''))) : '';
        $stVal = $stCol !== null ? trim((string)($r[$stCol] ?? '')) : '';
        $gpRaw = $gpCol !== null ? trim((string)($r[$gpCol] ?? '')) : '';
        $gpNum = $gpRaw !== '' ? parseResultNum($gpRaw) : null;

        $explicitPass = ($stVal !== '' && preg_match('/\b(pass|passed|completed|cleared)\b|^\s*p\s*$/i', $stVal));
        $rowFailed = false;
        if ($letter !== '' && preg_match('/^(?:f|ab|absent|fail|ra|w|wh)$/i', $letter)) {
            $rowFailed = true;
        } elseif ($stVal !== '' && preg_match('/\b(fail|failed|absent|ab|ra|reappear|backlog)\b|^\s*f\s*$/i', $stVal)) {
            $rowFailed = true;
        } elseif (!$explicitPass && $gpNum !== null && $gpNum == 0.0) {
            $rowFailed = true;
        }

        if ($rowFailed) {
            $sCode = ($codeIdx !== null && $codeIdx !== $nameIdx) ? trim((string)($r[$codeIdx] ?? '')) : '';
            $sName = $nameIdx !== null ? trim((string)($r[$nameIdx] ?? '')) : '';
            $addFailed($sCode, $sName, $letter !== '' && $letter !== '-' ? $letter : 'F');
        }
    }

    // Union with computeResultSummary() subject fail detection for extra safety on grade-point-only tables
    $sum = computeResultSummary($cols, $rows, $lbl, (string)($chosen['meta_text'] ?? ''), true);
    if ($sum !== null && !empty($sum['subjects'])) {
        if ($subjectCount === 0) $subjectCount = count($sum['subjects']);
        foreach ($sum['subjects'] as $sub) {
            if (!empty($sub['passed'])) continue;
            $subNameCheck = trim((string)($sub['name'] ?? ''));
            if ($subNameCheck === '' || isResultFooterRow([$subNameCheck])) continue;
            $addFailed((string)($sub['code'] ?? ''), $subNameCheck, (string)($sub['grade'] ?? 'F'));
        }
    }

    $failedSubjects = array_values($failedByKey);
    $passed = count($failedSubjects) === 0 && !$explicitOverallFail;

    return [
        'ok' => true,
        'summary' => [
            'label' => $lbl,
            'sgpa' => $sgpaInfo['sgpa'],
            'credits' => $sgpaInfo['credits'],
            'sgpa_source' => $sgpaInfo['sgpa_source'],
            'sgpa_warning' => $sgpaInfo['sgpa_warning'],
        ],
        'passed' => $passed,
        'failed_subjects' => $failedSubjects,
        'failed_count' => count($failedSubjects),
        'subject_count' => $subjectCount > 0 ? $subjectCount : (int)$sgpaInfo['gp_rows'],
        'sgpa_source' => $sgpaInfo['sgpa_source'],
        'sgpa_warning' => $sgpaInfo['sgpa_warning'],
    ];
}

function sendDocumentFile($chat, $filePath, $filename, $caption = '') {
    if ($chat === null || $chat === '' || !is_file($filePath)) return false;
    $payload = [
        'chat_id' => (string)$chat,
        'document' => new CURLFile($filePath, 'text/csv', $filename),
    ];
    if ($caption !== '') $payload['caption'] = substr((string)$caption, 0, 1000);
    $res = tg('sendDocument', $payload, true, 20);
    if (empty($res['ok'])) {
        throw new Exception('Telegram refused the CSV document.');
    }
    return true;
}

const CLASS_ANALYSIS_CACHE_TTL = 180; // 3-minute fast cache (bypass with `refresh`)

function classAnalysisCachePath($portalUrl, $semQuery, $startRoll, $endRoll) {
    $key = hash('sha256', strtolower(trim((string)$portalUrl)) . '|' . strtolower(trim((string)$semQuery)) . '|' . strtoupper($startRoll) . '|' . strtoupper($endRoll));
    return BOT_DIR . '/analysis_cache_' . substr($key, 0, 16) . '.json';
}

function loadClassAnalysisCache($portalUrl, $semQuery, $startRoll, $endRoll, $ttl = CLASS_ANALYSIS_CACHE_TTL) {
    $file = classAnalysisCachePath($portalUrl, $semQuery, $startRoll, $endRoll);
    if (!is_file($file)) return null;
    $data = readJson($file);
    if (!is_array($data) || empty($data['report']) || !is_array($data['report'])) return null;
    $age = time() - (int)($data['ts'] ?? 0);
    if ($age < 0 || $age > $ttl) return null;
    $report = $data['report'];
    if (!empty($report['aborted_reason']) || empty($report['stats']['analyzed'])) return null;
    return $report;
}

function saveClassAnalysisCache($portalUrl, $semQuery, $startRoll, $endRoll, array $report) {
    if (!empty($report['aborted_reason']) || empty($report['stats']['analyzed'])) return;
    if (!is_dir(BOT_DIR)) @mkdir(BOT_DIR, 0700, true);
    $file = classAnalysisCachePath($portalUrl, $semQuery, $startRoll, $endRoll);
    writeJson($file, ['ts' => time(), 'report' => $report]);
}

function buildClassAnalysisReport(array $opts) {
    $semQuery = trim((string)($opts['sem_query'] ?? ''));
    $mode = 'cache';
    $rolls = is_array($opts['rolls'] ?? null) ? $opts['rolls'] : parseAnalyzeRollRange()['rolls'];
    $startRoll = (string)($opts['start_roll'] ?? ($rolls[0] ?? DEFAULT_CLASS_ROLL_START));
    $endRoll = (string)($opts['end_roll'] ?? ($rolls[count($rolls) - 1] ?? DEFAULT_CLASS_ROLL_END));
    $semLabel = $semQuery !== '' ? normalizeDisplaySemLabel($semQuery) : 'Latest Semester';

    $students = [];
    $skipped = [];
    $abortReason = '';

    $buildStudentRecord = function ($roll, array $fetched) use ($semQuery, $semLabel) {
        if (empty($fetched['ok']) || empty($fetched['tables'])) {
            return ['ok' => false, 'error' => (string)($fetched['error'] ?? 'No result found')];
        }
        $extracted = extractClassAnalysisSummaryFromTables($fetched['tables'], $semQuery);
        if (empty($extracted['ok'])) {
            return ['ok' => false, 'error' => (string)($extracted['error'] ?? 'Unable to parse SGPA')];
        }
        $sum = $extracted['summary'];
        $sgpa = round((float)($sum['sgpa'] ?? 0), 2);
        return [
            'ok' => true,
            'student' => [
                'roll' => $roll,
                'student_name' => sanitizeStudentName($fetched['student_name'] ?? ''),
                'label' => (string)($sum['label'] ?? $semLabel),
                'sgpa' => $sgpa,
                'credits' => round((float)($sum['credits'] ?? 0), 1),
                'passed' => (bool)$extracted['passed'],
                'failed_count' => (int)$extracted['failed_count'],
                'failed_subjects' => $extracted['failed_subjects'],
                'subject_count' => (int)$extracted['subject_count'],
                'sgpa_source' => (string)($extracted['sgpa_source'] ?? ($sum['sgpa_source'] ?? 'not found')),
                'sgpa_warning' => (string)($extracted['sgpa_warning'] ?? ($sum['sgpa_warning'] ?? '')),
                'source' => 'erp_dashboard',
                'rank' => 0,
                'top_mark' => '',
            ],
        ];
    };

    foreach ($rolls as $roll) {
        try {
            $res = $buildStudentRecord($roll, loadCachedStudentResultTables($roll));
            if (!empty($res['ok'])) $students[] = $res['student'];
            else $skipped[] = ['roll' => $roll, 'reason' => (string)($res['error'] ?? 'No ERP dashboard snapshot')];
        } catch (Throwable $e) {
            $skipped[] = ['roll' => $roll, 'reason' => $e->getMessage()];
            logBotError("analyze $roll", $e);
        }
    }

    // Sort strictly top to bottom (Top 1 first → last / Top 66):
    // Passed students first by SGPA DESC, then Failed students by SGPA DESC, fewer fails first, roll ASC.
    usort($students, function ($a, $b) {
        if ($a['passed'] !== $b['passed']) return $a['passed'] ? -1 : 1;
        if ($a['sgpa'] !== $b['sgpa']) return ($b['sgpa'] <=> $a['sgpa']);
        if ($a['failed_count'] !== $b['failed_count']) return ($a['failed_count'] <=> $b['failed_count']);
        return strnatcasecmp($a['roll'], $b['roll']);
    });

    // Assign competition ranks (ties share rank for Top 3, e.g. 1, 1, 3) from #1 down to last
    $top3 = [];
    $failures = [];
    $prevScoreKey = null;
    $currentRank = 0;
    $idx = 0;
    foreach ($students as &$st) {
        $idx++;
        $scoreKey = number_format($st['sgpa'], 2, '.', '');
        if ($st['passed']) {
            if ($prevScoreKey === null || $scoreKey !== $prevScoreKey) {
                $currentRank = $idx;
                $prevScoreKey = $scoreKey;
            }
            $st['rank'] = $currentRank;
            if ($currentRank <= 3) {
                $st['top_mark'] = 'TOP ' . $currentRank;
                $top3[] = $st;
            }
        } else {
            $st['rank'] = $idx;
            $st['top_mark'] = 'FAIL';
            $failures[] = $st;
        }
    }
    unset($st);

    // Keep failures ordered top-to-bottom by SGPA DESC, then failed_count ASC, roll ASC
    usort($failures, function ($a, $b) {
        if ($a['sgpa'] !== $b['sgpa']) return ($b['sgpa'] <=> $a['sgpa']);
        if ($a['failed_count'] !== $b['failed_count']) return ($a['failed_count'] <=> $b['failed_count']);
        return strnatcasecmp($a['roll'], $b['roll']);
    });

    $analyzedCount = count($students);
    $passedCount = $analyzedCount - count($failures);
    $failedCount = count($failures);
    $passRate = $analyzedCount > 0 ? round(($passedCount * 100.0) / $analyzedCount, 1) : 0.0;

    $avgSgpa = 0.0;
    $highestSgpa = 0.0;
    $lowestSgpa = 0.0;
    $warningsCount = 0;
    if ($analyzedCount > 0) {
        $sgpas = array_column($students, 'sgpa');
        $avgSgpa = round(array_sum($sgpas) / $analyzedCount, 2);
        $highestSgpa = round(max($sgpas), 2);
        $lowestSgpa = round(min($sgpas), 2);
        foreach ($students as $st) {
            if (!empty($st['sgpa_warning'])) $warningsCount++;
        }
    }

    $report = [
        'ok' => true,
        'cached' => false,
        'aborted_reason' => $abortReason,
        'mode' => $mode,
        'source_url' => 'ERP Dashboard snapshots',
        'sem_query' => $semQuery,
        'sem_label' => $semLabel,
        'roll_start' => $startRoll,
        'roll_end' => $endRoll,
        'stats' => [
            'total_in_range' => count($rolls),
            'analyzed' => $analyzedCount,
            'passed' => $passedCount,
            'failed' => $failedCount,
            'skipped' => count($skipped),
            'pass_rate' => $passRate,
            'avg_sgpa' => $avgSgpa,
            'highest_sgpa' => $highestSgpa,
            'lowest_sgpa' => $lowestSgpa,
            'warnings_count' => $warningsCount,
        ],
        'top3' => $top3,
        'failures' => $failures,
        'students' => $students,
        'skipped' => $skipped,
        'generated_at_ist' => indiaNow() . ' IST',
    ];

    return $report;
}

// Sends a high-resolution PBSCERP Navy & Gold Class Result Analysis card (KPIs + Top 3 SGPA + Failures).
function sendClassAnalysisCard(array $analysis) {
    if (!canDraw()) return false;

    $stats = $analysis['stats'];
    $top3 = array_slice($analysis['top3'] ?? [], 0, 6); // supports ties without overflowing
    $failures = array_slice($analysis['failures'] ?? [], 0, 18);
    $extraFails = max(0, count($analysis['failures'] ?? []) - count($failures));

    $W = 1140;
    $padX = 36;
    $headerH = 144;
    $kpiH = 108;
    $topRowH = 68;
    $topSectionH = 54 + max(1, count($top3)) * ($topRowH + 8) + 12;
    $failRowH = 44;
    $failSectionH = 56 + (count($failures) > 0 ? count($failures) * $failRowH + ($extraFails > 0 ? 34 : 12) : 52);
    $footerH = 56;
    $H = $headerH + 24 + $kpiH + 24 + $topSectionH + 22 + $failSectionH + 26 + $footerH;

    $im = canvas($W, $H, '#eef2f7');

    // College Navy Header + Gold Rule
    box($im, 0, 0, $W, $headerH - 5, '#0f2547');
    box($im, 0, $headerH - 5, $W, $headerH, '#eab308');
    text($im, 42, 42, 'CLASS RESULT ANALYSIS', 30, '#ffffff', true, 'l');
    text($im, 42, 82, "{$analysis['sem_label']}  •  {$analysis['roll_start']} to {$analysis['roll_end']}  •  Semester SGPA", 17, '#facc15', true, 'l');
    $srcText = $analysis['mode'] === 'cache' ? 'Source: Saved bot snapshots' : 'Source: Configured results portal';
    text($im, 42, 114, "$srcText  •  Generated {$analysis['generated_at_ist']}", 12, '#cbd5e1', false, 'l');

    // Top right Pass Rate badge
    box($im, $W - 208, 28, $W - 42, 110, '#facc15', 14);
    box($im, $W - 205, 31, $W - 45, 107, '#fef9c3', 12);
    text($im, $W - 125, 58, number_format($stats['pass_rate'], 1) . '%', 29, '#0f2547', true, 'm');
    text($im, $W - 125, 92, 'PASS RATE', 10, '#0f2547', true, 'm');

    // KPI Row
    $ky = $headerH + 24;
    $kItems = [
        ['ANALYZED', "{$stats['analyzed']} / {$stats['total_in_range']}", '#0f2547'],
        ['PASSED', (string)$stats['passed'], '#1b7f4b'],
        ['FAILED', (string)$stats['failed'], '#b3372f'],
        ['AVG SGPA', number_format($stats['avg_sgpa'], 2), '#1e3a8a'],
        ['HIGHEST', number_format($stats['highest_sgpa'], 2), '#0f2547'],
    ];
    $kgap = 14;
    $kw = ($W - $padX * 2 - $kgap * (count($kItems) - 1)) / count($kItems);
    foreach ($kItems as $i => [$lbl, $val, $clr]) {
        $kx = $padX + $i * ($kw + $kgap);
        box($im, $kx, $ky, $kx + $kw, $ky + $kpiH, '#cbd5e1', 12);
        box($im, $kx + 1, $ky + 1, $kx + $kw - 1, $ky + $kpiH - 1, '#ffffff', 11);
        text($im, $kx + $kw / 2, $ky + 32, $lbl, 11, '#64748b', true, 'm');
        text($im, $kx + $kw / 2, $ky + 72, $val, 28, $clr, true, 'm');
    }

    // Top 3 SGPA Leaderboard
    $ty = $ky + $kpiH + 24;
    text($im, $padX + 4, $ty + 18, 'TOP 3 SGPA STUDENTS', 17, '#0f2547', true, 'l');
    text($im, $W - $padX, $ty + 18, 'Ranked Top 1 to last by Semester SGPA', 12, '#64748b', false, 'r');
    $ty += 42;

    if (!$top3) {
        box($im, $padX, $ty, $W - $padX, $ty + $topRowH, '#cbd5e1', 12);
        box($im, $padX + 1, $ty + 1, $W - $padX - 1, $ty + $topRowH - 1, '#ffffff', 11);
        text($im, $W / 2, $ty + $topRowH / 2, 'No passed students available to rank.', 15, '#64748b', false, 'm');
        $ty += $topRowH + 16;
    } else {
        $rankStyles = [
            1 => ['#d97706', '#fef3c7', '#78350f', '#1 GOLD'],
            2 => ['#64748b', '#f1f5f9', '#1e293b', '#2 SILVER'],
            3 => ['#b45309', '#ffedd5', '#7c2d12', '#3 BRONZE'],
        ];
        foreach ($top3 as $st) {
            $r = (int)$st['rank'];
            [$bdr, $bg, $fg, $badge] = $rankStyles[$r] ?? ['#cbd5e1', '#ffffff', '#0f2547', "#$r"];
            box($im, $padX, $ty, $W - $padX, $ty + $topRowH, $bdr, 12);
            box($im, $padX + 2, $ty + 2, $W - $padX - 2, $ty + $topRowH - 2, $bg, 10);

            box($im, $padX + 14, $ty + 14, $padX + 136, $ty + $topRowH - 14, $bdr, 8);
            text($im, $padX + 75, $ty + $topRowH / 2, $badge, 12, '#ffffff', true, 'm');

            text($im, $padX + 158, $ty + 25, $st['roll'], 19, '#0f2547', true, 'l');
            $nm = $st['student_name'] !== '' ? fit($st['student_name'], 440, 13)[0] : $st['label'];
            text($im, $padX + 158, $ty + 48, $nm, 13, '#475569', false, 'l');

            text($im, $W - $padX - 210, $ty + 26, 'SEM SGPA', 10, '#64748b', true, 'm');
            text($im, $W - $padX - 210, $ty + 47, number_format($st['sgpa'], 2), 20, $fg, true, 'm');

            $crStr = $st['credits'] > 0 ? formatMarksValue($st['credits']) : '-';
            text($im, $W - $padX - 102, $ty + 26, 'CREDITS', 10, '#64748b', true, 'm');
            text($im, $W - $padX - 102, $ty + 47, $crStr, 17, '#0f2547', true, 'm');

            text($im, $W - $padX - 20, $ty + $topRowH / 2, 'PASS', 13, '#1b7f4b', true, 'r');
            $ty += $topRowH + 8;
        }
        $ty += 8;
    }

    // Failures / Backlog Section
    $fy = $ty + 18;
    text($im, $padX + 4, $fy + 18, 'FAILURES & BACKLOGS (' . count($analysis['failures'] ?? []) . ')', 17, '#8f2620', true, 'l');
    $fy += 40;

    if (!$failures) {
        box($im, $padX, $fy, $W - $padX, $fy + 52, '#1b7f4b', 12);
        box($im, $padX + 2, $fy + 2, $W - $padX - 2, $fy + 50, '#e6f4ec', 10);
        text($im, $W / 2, $fy + 26, 'Zero failures recorded in the analyzed range.', 15, '#145a36', true, 'm');
    } else {
        $boxH = count($failures) * $failRowH + ($extraFails > 0 ? 34 : 12);
        box($im, $padX, $fy, $W - $padX, $fy + $boxH, '#dc2626', 12);
        box($im, $padX + 2, $fy + 2, $W - $padX - 2, $fy + $boxH - 2, '#ffffff', 10);

        foreach ($failures as $i => $f) {
            $ry = $fy + 6 + $i * $failRowH;
            if ($i % 2 === 1) box($im, $padX + 10, $ry, $W - $padX - 10, $ry + $failRowH, '#fef2f2', 6);
            $midY = $ry + $failRowH / 2;
            text($im, $padX + 22, $midY, '#' . $f['rank'] . ' ' . $f['roll'], 13, '#8f2620', true, 'l');
            text($im, $padX + 178, $midY, 'SGPA ' . number_format($f['sgpa'], 2), 12, '#475569', false, 'l');
            $subTxt = !empty($f['failed_subjects']) ? implode(', ', $f['failed_subjects']) : 'Overall fail';
            $subFit = fit($subTxt, 590, 12)[0];
            text($im, $padX + 306, $midY, $subFit, 12, '#7f1d1d', false, 'l');
            text($im, $W - $padX - 22, $midY, $f['failed_count'] > 0 ? ($f['failed_count'] . ' fail') : 'FAIL', 12, '#b3372f', true, 'r');
        }
        if ($extraFails > 0) {
            text($im, $padX + 22, $fy + 6 + count($failures) * $failRowH + 17, "+$extraFails more failed student(s) listed in the full analyzed CSV sheet.", 12, '#8f2620', true, 'l');
        }
    }

    // Bottom Navy Footer
    $footY = $H - $footerH;
    box($im, 0, $footY, $W, $H, '#0f2547');
    text($im, 42, $footY + $footerH / 2, 'Skipped / unavailable rolls: ' . $stats['skipped'] . '  •  Semester SGPA only  •  Admin-only summary', 12, '#cbd5e1', false, 'l');
    text($im, $W - 42, $footY + $footerH / 2, 'PBSCERP Bot  •  Developed by Chandu Akoju', 12, '#facc15', true, 'r');

    sendImage($im);
    imagedestroy($im);
    return true;
}

function sendAnalysisCsvDocument($chat, array $analysis) {
    $safeSem = preg_replace('/[^a-z0-9]+/i', '_', strtolower((string)($analysis['sem_query'] ?: 'latest')));
    $filename = "PBSC_{$analysis['roll_start']}_{$analysis['roll_end']}_{$safeSem}_sgpa_ranking.csv";
    $dir = baseDir();
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $tmp = $dir . '/analysis_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.csv';

    try {
        $fh = fopen($tmp, 'w');
        if (!$fh) throw new Exception('Could not create temporary CSV file.');
        // UTF-8 BOM for clean Excel compatibility
        fwrite($fh, "\xEF\xBB\xBF");

        fputcsv($fh, ['PBSCERP Class Result Analysis', $analysis['sem_label'], "{$analysis['roll_start']} to {$analysis['roll_end']}", "Generated: {$analysis['generated_at_ist']}"]);
        $s = $analysis['stats'];
        fputcsv($fh, ['Analyzed', $s['analyzed'], 'Passed', $s['passed'], 'Failed', $s['failed'], 'Pass %', $s['pass_rate'] . '%', 'Avg SGPA', number_format($s['avg_sgpa'], 2, '.', ''), 'Highest SGPA', number_format($s['highest_sgpa'], 2, '.', ''), 'Skipped', $s['skipped']]);
        fputcsv($fh, []);

        fputcsv($fh, [
            'Rank', 'Roll No', 'Student Name', 'Status', 'Top 3 Mark',
            'Sem SGPA', 'Credits', 'Subjects', 'Failed Count', 'Failed Subjects', 'SGPA Source', 'Note', 'Source',
        ]);

        foreach ($analysis['students'] ?? [] as $st) {
            fputcsv($fh, array_map('csvSafeCell', [
                $st['rank'],
                $st['roll'],
                $st['student_name'],
                $st['passed'] ? 'PASS' : 'FAIL',
                $st['top_mark'],
                number_format($st['sgpa'], 2, '.', ''),
                $st['credits'] > 0 ? formatMarksValue($st['credits']) : '',
                (int)($st['subject_count'] ?? 0),
                $st['failed_count'],
                implode('; ', $st['failed_subjects'] ?? []),
                (string)($st['sgpa_source'] ?? 'not found'),
                (string)($st['sgpa_warning'] ?? ''),
                $st['source'],
            ]));
        }

        if (!empty($analysis['skipped'])) {
            fputcsv($fh, []);
            fputcsv($fh, ['Unavailable / Skipped Rolls', 'Reason']);
            foreach ($analysis['skipped'] as $sk) {
                fputcsv($fh, array_map('csvSafeCell', [$sk['roll'], $sk['reason']]));
            }
        }
        fclose($fh);

        $caption = "Ranked Sheet Top 1 to {$s['analyzed']} ({$analysis['sem_label']} — SGPA)\n"
            . "Analyzed: {$s['analyzed']} | Passed: {$s['passed']} | Failed: {$s['failed']} | Pass Rate: {$s['pass_rate']}%";
        return sendDocumentFile($chat, $tmp, $filename, $caption);
    } finally {
        if (is_file($tmp)) @unlink($tmp);
    }
}

function sendChunkedAdminText($text) {
    $chunks = [];
    $cur = '';
    foreach (explode("\n", (string)$text) as $line) {
        if (strlen($cur) + strlen($line) + 1 > 3600) {
            if ($cur !== '') $chunks[] = $cur;
            $cur = $line;
        } else {
            $cur = $cur === '' ? $line : ($cur . "\n" . $line);
        }
    }
    if ($cur !== '') $chunks[] = $cur;
    foreach ($chunks as $chunk) say($chunk);
}

// STRICTLY ADMIN-ONLY: Analyzes 253301P–253366P (or custom range) ranked Top 1 to last by Semester SGPA.
// Reads saved ERP dashboard snapshots for registered consenting users (external statement-of-marks portal removed).
function adminAnalyzeClassResults($adminChat, $rawArg = '', $sendTelegram = true) {
    global $CURRENT_CHAT, $CURRENT_CHATS;
    $prevChat = $CURRENT_CHAT;
    $prevChats = $CURRENT_CHATS;
    @set_time_limit(120);

    $opts = parseAdminAnalyzeArgs($rawArg);
    $semLabel = $opts['sem_query'] !== '' ? normalizeDisplaySemLabel($opts['sem_query']) : 'Latest Semester';

    if ($sendTelegram && $adminChat !== null) {
        $CURRENT_CHAT = $adminChat;
        $CURRENT_CHATS = null;
        say("Analyzing {$opts['start_roll']} to {$opts['end_roll']} (" . count($opts['rolls']) . " rolls)\n"
            . "Semester: $semLabel | Ranking: SGPA (Top 1 to last)\nSource: ERP Dashboard snapshots");
    }

    try {
        $analysis = buildClassAnalysisReport($opts);

        if ($sendTelegram && $adminChat !== null) {
            $CURRENT_CHAT = $adminChat;
            $CURRENT_CHATS = null;

            if (!empty($analysis['aborted_reason'])) {
                say("Analysis paused: {$analysis['aborted_reason']}");
            }

            $s = $analysis['stats'];
            if ($s['analyzed'] === 0) {
                $notes = [];
                foreach (array_slice($analysis['skipped'], 0, 10) as $sk) {
                    $notes[] = "- {$sk['roll']}: {$sk['reason']}";
                }
                say("No results could be analyzed for {$analysis['roll_start']} to {$analysis['roll_end']} ({$analysis['sem_label']})."
                    . ($notes ? "\n\nSample reasons:\n" . implode("\n", $notes) : ''));
                return $analysis;
            }

            // 1. High-resolution Navy & Gold Class Analysis Card (KPIs + Top 3 SGPA + Failures)
            sendClassAnalysisCard($analysis);

            // 2. Full Ranked Sheet PNG table(s) from #1 to last using existing sendCard()
            if (canDraw()) {
                $sheetRows = [];
                foreach ($analysis['students'] as $st) {
                    $markCell = cell($st['top_mark'] !== '' ? $st['top_mark'] : 'PASS');
                    if ($st['passed'] && $st['rank'] <= 3) $markCell['c'] = '#b45309';
                    elseif ($st['passed']) $markCell['c'] = '#1b7f4b';
                    else $markCell['c'] = '#b3372f';

                    $nmCell = safeTruncate($st['student_name'] !== '' ? $st['student_name'] : '-', 22);

                    $statusCell = cell($st['passed'] ? 'PASS' : 'FAIL');
                    $failSubStr = safeTruncate(!empty($st['failed_subjects']) ? implode(', ', $st['failed_subjects']) : '-', 36);

                    $sheetRows[] = [
                        cell((string)$st['rank']),
                        cell($st['roll']),
                        cell($nmCell),
                        cell(number_format($st['sgpa'], 2)),
                        $markCell,
                        $statusCell,
                        cell($failSubStr),
                    ];
                }
                sendCard(
                    "Ranked sheet (#1 to #{$s['analyzed']}) — {$analysis['sem_label']}",
                    "{$analysis['roll_start']} to {$analysis['roll_end']} • {$s['analyzed']} students • Semester SGPA",
                    ['#', 'Roll No', 'Name', 'SGPA', 'Mark', 'Status', 'Failed Subjects'],
                    $sheetRows,
                    null,
                    22
                );
            }

            // 3. Full Top-to-Bottom Telegram Text Summary (chunked safely under 4096 chars)
            $lines = [
                "CLASS ANALYSIS SUMMARY ({$analysis['sem_label']} — SGPA TOP 1 TO {$s['analyzed']})",
                "Range: {$analysis['roll_start']} to {$analysis['roll_end']}",
                "Analyzed: {$s['analyzed']}/{$s['total_in_range']} | Passed: {$s['passed']} | Failed: {$s['failed']} | Skipped: {$s['skipped']}",
                "Pass Rate: {$s['pass_rate']}% | Avg SGPA: " . number_format($s['avg_sgpa'], 2) . " | Highest: " . number_format($s['highest_sgpa'], 2),
                '',
                'TOP 3 SGPA STUDENTS:',
            ];
            if (!$analysis['top3']) {
                $lines[] = '- None (no passed records found)';
            } else {
                foreach ($analysis['top3'] as $st) {
                    $namePart = $st['student_name'] !== '' ? " ({$st['student_name']})" : '';
                    $subjTag = !empty($st['subject_count']) ? " ({$st['subject_count']} subj)" : '';
                    $lines[] = "#{$st['rank']} {$st['roll']}$namePart — SGPA " . number_format($st['sgpa'], 2) . $subjTag;
                }
            }

            $lines[] = '';
            $lines[] = "FULL CLASS RANKING (TOP 1 TO #{$s['analyzed']}):";
            foreach ($analysis['students'] as $st) {
                $nmShort = $st['student_name'] !== '' ? ' ' . safeTruncate($st['student_name'], 27) : '';
                $statusTag = $st['passed'] ? 'PASS' : 'FAIL (' . ($st['failed_count'] > 0 ? $st['failed_count'] : 'overall') . ')';
                $lines[] = "#{$st['rank']} {$st['roll']}$nmShort — SGPA " . number_format($st['sgpa'], 2) . " | $statusTag";
            }

            $lines[] = '';
            $lines[] = 'FAILURES WITH ROLL NOS (' . count($analysis['failures']) . '):';
            if (!$analysis['failures']) {
                $lines[] = '- Zero failures!';
            } else {
                foreach ($analysis['failures'] as $f) {
                    $subPart = !empty($f['failed_subjects']) ? implode(', ', $f['failed_subjects']) : 'Overall fail';
                    $lines[] = "- #{$f['rank']} {$f['roll']} | SGPA " . number_format($f['sgpa'], 2) . " | $subPart";
                }
            }
            $lines[] = '';
            $lines[] = 'Note: Values are Semester SGPA only (excluding Cls Avg & CGPA). Check the CSV "SGPA Source" column to verify.';
            if (!empty($s['warnings_count'])) {
                $lines[] = "Warning: {$s['warnings_count']} student row(s) had a parsing note — review the \"Note\" column in the CSV.";
            }

            if (!empty($analysis['skipped'])) {
                $lines[] = '';
                $lines[] = 'SKIPPED / UNAVAILABLE (' . count($analysis['skipped']) . '):';
                foreach (array_slice($analysis['skipped'], 0, 25) as $sk) {
                    $lines[] = "- {$sk['roll']}: {$sk['reason']}";
                }
                if (count($analysis['skipped']) > 25) {
                    $lines[] = '(+' . (count($analysis['skipped']) - 25) . ' more listed in the CSV file)';
                }
            }
            sendChunkedAdminText(implode("\n", $lines));

            // 4. Downloadable Excel-compatible CSV analyzed sheet (Top 1 to last)
            try {
                sendAnalysisCsvDocument($adminChat, $analysis);
            } catch (Throwable $e) {
                logBotError('analyze csv upload', $e);
                say('Note: Could not upload CSV file (' . $e->getMessage() . '). Summary and images were sent above.');
            }
        }

        return $analysis;
    } finally {
        $CURRENT_CHAT = $prevChat;
        $CURRENT_CHATS = $prevChats;
    }
}

// ---------- change alerts ----------
function keyed(array $t) {
    $ids = [];
    foreach ($t['cols'] as $i => $c)
        if (preg_match('/subject|course|code|name|title|sem|date|period|exam/i', $c)
            && !preg_match('/held|attend|present|absent|total|%/i', $c)) $ids[] = $i;
    $out = [];
    foreach ($t['rows'] as $r) {
        if (isTotal($r)) $key = 'Total';
        else {
            $parts = [];
            foreach ($ids as $i) $parts[] = $r[$i];
            if (!$parts) foreach ($r as $v) if (!is_numeric($v)) { $parts[] = $v; break; }
            $key = implode(' ', $parts);
        }
        $k = $key; for ($n = 2; isset($out[$k]); $n++) $k = "$key #$n";
        $out[$k] = $r;
    }
    return $out;
}

// Uses headings only, so changing numbers do not make a table look new
function tableId(array $t) { return $t['title'] . '|' . implode('|', $t['cols']); }

function sendChanges($name, array $t, array $before, array $periodGroups = []) {
    $now = keyed($t);
    $changed = [];
    foreach ($now as $key => $r)
        if (($before[$key] ?? null) !== $r) $changed[$key] = $r;
    if (!$changed) return false;

    if (!canDraw()) {
        $text = trim("$name changed {$t['title']}") . "\n";
        foreach ($periodGroups as $grp) {
            $labels = array_map(function ($tag) { return $tag['period'] . ' ' . $tag['status']; }, $grp['tags']);
            $text .= "\n{$grp['label']}: " . implode(' · ', $labels);
        }
        $rows = [];
        foreach ($changed as $key => $r) {
            if (isset($before[$key])) $rows[] = array_merge(['Before'], $before[$key]);
            $rows[] = array_merge(['Now'], $r);
        }
        if ($periodGroups) say($text);
        sendText(trim("$name Comparison  {$t['title']}"), array_merge(['State'], $t['cols']), $rows);
        return true;
    }

    $attendance = isAttendance($t);
    $rows = []; $total = null;
    foreach ($changed as $key => $r) {
        $old = $before[$key] ?? null;
        if (!$attendance) {
            $row = [];
            foreach ($r as $i => $v) $row[] = cell($v, $old && ($old[$i] ?? '') !== $v ? ($old[$i] ?? '') : null);
            $rows[] = $row;
        } elseif (!isTotal($r)) {
            $s = stats($t, $r); $o = $old ? stats($t, $old) : null;
            $row = [cell($s['name'])];
            foreach (['h', 'a', 'ab'] as $f) $row[] = cell($s[$f], $o[$f] ?? null);
            $row[] = cell(number_format($s['p'], 1), $o ? number_format($o['p'], 1) : null);
            $row[4]['c'] = $s['p'] >= getStudentTarget() ? '#16a34a' : '#dc2626';
            $rows[] = $row;
        }
    }
    if (!$attendance) {
        sendCard("$name changed", $t['title'] ?: 'New and updated rows', $t['cols'], $rows);
        return true;
    }
    $targetPct = getStudentTarget();
    foreach ($now as $key => $r) {
        if (!isTotal($r)) continue;
        $s = stats($t, $r);
        $note = need($s['a'], $s['h'], $targetPct) . '.';
        if (isset($before[$key])) {
            $o = stats($t, $before[$key]);
            $note = "Was {$o['a']} / {$o['h']} (" . number_format($o['p'], 1) . "%). $note";
        }
        $total = ['left' => "TOTAL  {$s['a']} / {$s['h']}", 'right' => number_format($s['p'], 1) . '%',
                  'note' => $note, 'c' => $s['p'] >= $targetPct ? '#16a34a' : '#dc2626'];
    }
    if ($rows || $periodGroups) {
        if ($periodGroups) {
            sendPeriodTagCard('Attendance changed', 'Big number is now, small number is before',
                $periodGroups, ['Subject', 'Held', 'Done', 'Absent', '%'], $rows, $total);
        } else {
            sendCard('Attendance changed', 'Big number is now, small number is before',
                ['Subject', 'Held', 'Done', 'Absent', '%'], $rows, $total);
        }
        return true;
    }
    return false;
}

// Extracts overall attended/held totals from attendance tables.
function extractOverallAttendance(array $tables) {
    foreach ($tables as $t) {
        if (!isAttendance($t)) continue;
        foreach ($t['rows'] as $r) {
            if (!isTotal($r)) continue;
            $x = stats($t, $r);
            return [
                'attended' => $x['a'],
                'held' => $x['h'],
                'absent' => $x['ab'],
                'percent' => $x['h'] > 0 ? round($x['a'] * 100 / $x['h'], 2) : 0.0,
                'classes_needed' => classesNeededCount($x['a'], $x['h']),
            ];
        }
    }
    return null;
}

// Immediate once-on-drop below 75% (or student's custom target) alert, plus once-daily reminder at or after 07:00 IST until target is reached.
function checkBelow75Alert(array $tables, $roll = '') {
    $overall = extractOverallAttendance($tables);
    if (!$overall || $overall['held'] <= 0) return;
    $ist = new DateTimeZone('Asia/Kolkata');
    $now = new DateTime('now', $ist);
    $today = $now->format('Y-m-d');
    $hour = (int)$now->format('G');
    $file = botDir() . '/below75.json';
    $state = readJson($file);
    $p = $overall['percent'];
    $a = $overall['attended'];
    $h = $overall['held'];
    $needed75 = classesNeededCount($a, $h, (float)MIN_PERCENT);
    $target = getStudentTarget();
    $hasCustomTarget = ($target > MIN_PERCENT);
    $targetLabel = formatTargetPct($target);
    $neededTarget = classesNeededCount($a, $h, $target);

    if ($roll === '') {
        $maybeHash = basename(botDir());
        if ($maybeHash !== '' && is_file(userFile($maybeHash))) {
            $roll = (string)(readJson(userFile($maybeHash))['roll'] ?? '');
        }
    }

    // Track mandatory 75% status in below75.json independently so admin /admin below75 stays accurate.
    $isBelow75 = ($p < MIN_PERCENT);
    $daysPlan75 = $isBelow75 ? consecutiveDaysNeededFromTimetable($needed75, $roll) : null;
    $isBelowTarget = ($p < $target);
    $daysPlanTarget = $isBelowTarget ? consecutiveDaysNeededFromTimetable($neededTarget, $roll) : null;

    $formatDaysLine = function (?array $daysPlan) {
        if ($daysPlan === null) return '';
        $dayWord = $daysPlan['days'] === 1 ? 'day' : 'days';
        return "\nDays needed (from today): {$daysPlan['days']} continuous class $dayWord (Day Order {$daysPlan['start_day_order']} onwards, {$daysPlan['total_classes']} classes by {$daysPlan['end_date_label']})";
    };

    $targetFile = studentTargetFile();
    $targetState = $hasCustomTarget ? readJson($targetFile) : [];

    // Update mandatory 75% state snapshot.
    $nextState = $state;
    $nextState['is_below'] = $isBelow75;
    $nextState['last_percent'] = $p;
    $nextState['attended'] = $a;
    $nextState['held'] = $h;
    $nextState['classes_needed'] = $isBelow75 ? $needed75 : 0;
    $nextState['days_needed'] = $isBelow75 ? ($daysPlan75 ? $daysPlan75['days'] : null) : 0;
    $nextState['days_plan_label'] = $isBelow75 ? ($daysPlan75 ? $daysPlan75['short_label'] : null) : null;
    $nextState['target_percent'] = $target;
    $nextState['below_target'] = $isBelowTarget;
    $nextState['target_classes_needed'] = $isBelowTarget ? $neededTarget : 0;
    $nextState['target_days_needed'] = $isBelowTarget ? ($daysPlanTarget ? $daysPlanTarget['days'] : null) : 0;
    $nextState['target_days_plan_label'] = $isBelowTarget ? ($daysPlanTarget ? $daysPlanTarget['short_label'] : null) : null;
    if (!$isBelow75 && !empty($state['is_below'])) {
        $nextState['recovered_at'] = $now->format('Y-m-d H:i:s');
        unset($nextState['first_alert_date'], $nextState['last_alert_date'], $nextState['last_alert_at']);
    }

    if ($hasCustomTarget) {
        if (!$isBelowTarget) {
            if (!empty($targetState['is_below'])) {
                say("🎉 Target Reached: {$targetLabel}%\n\nGreat job! Your current attendance is " . number_format($p, 1) . "% ($a / $h classes). Daily reminders for your {$targetLabel}% target have stopped.");
                $targetState['recovered_at'] = $now->format('Y-m-d H:i:s');
            }
            $targetState['target_percent'] = $target;
            $targetState['is_below'] = false;
            writeJson($targetFile, $targetState);
            writeJson($file, $nextState);
            return;
        }

        $daysLine = $formatDaysLine($daysPlanTarget);
        $isExact100Unreachable = ($target >= 100 && $h > 0 && $a < $h);
        $targetProgressLine = $isExact100Unreachable
            ? "100% is unreachable after missing a class. Closest milestone (99%): Attend the next $neededTarget consecutive classes."
            : "To reach {$targetLabel}%: Attend the next $neededTarget consecutive classes.";
        $mandatoryNote = $isBelow75 ? "\n(Also below mandatory " . MIN_PERCENT . "% — need $needed75 classes to reach " . MIN_PERCENT . "%.)" : '';
        $wasBelowTarget = !empty($targetState['is_below']);
        $lastTargetAlertDate = (string)($targetState['last_alert_date'] ?? '');

        if (!$wasBelowTarget) {
            say("Attendance Alert: Below {$targetLabel}%\n\nCurrent attendance: " . number_format($p, 1) . "% ($a / $h classes)\n$targetProgressLine$daysLine$mandatoryNote\n\nYou will receive one daily reminder at 7:00 AM IST until you reach {$targetLabel}% or above.");
            $targetState['target_percent'] = $target;
            $targetState['is_below'] = true;
            $targetState['first_alert_date'] = $today;
            $targetState['last_alert_date'] = $today;
            $targetState['last_alert_at'] = $now->format('Y-m-d H:i:s');
            if ($isBelow75) {
                if (empty($nextState['first_alert_date'])) $nextState['first_alert_date'] = $today;
                $nextState['last_alert_date'] = $today;
                $nextState['last_alert_at'] = $now->format('Y-m-d H:i:s');
            }
        } elseif ($hour >= 7 && $lastTargetAlertDate !== $today) {
            say("Daily Attendance Reminder (7:00 AM IST)\n\nYour attendance is still below your {$targetLabel}% target.\nCurrent attendance: " . number_format($p, 1) . "% ($a / $h classes)\n$targetProgressLine$daysLine$mandatoryNote");
            $targetState['last_alert_date'] = $today;
            $targetState['last_alert_at'] = $now->format('Y-m-d H:i:s');
            if ($isBelow75) {
                $nextState['last_alert_date'] = $today;
                $nextState['last_alert_at'] = $now->format('Y-m-d H:i:s');
            }
        }
        $targetState['target_percent'] = $target;
        $targetState['is_below'] = true;
        writeJson($targetFile, $targetState);
        writeJson($file, $nextState);
        return;
    }

    if (!$isBelow75) {
        writeJson($file, $nextState);
        return;
    }

    $daysLine = $formatDaysLine($daysPlan75);
    $wasBelow = !empty($state['is_below']);
    $lastAlertDate = (string)($state['last_alert_date'] ?? '');

    if (!$wasBelow) {
        say("Attendance Alert: Below " . MIN_PERCENT . "%\n\nCurrent attendance: " . number_format($p, 1) . "% ($a / $h classes)\nTo reach " . MIN_PERCENT . "%: Attend the next $needed75 consecutive classes.$daysLine\n\nYou will receive one daily reminder at 7:00 AM IST until you reach " . MIN_PERCENT . "% or above.");
        $nextState['first_alert_date'] = $today;
        $nextState['last_alert_date'] = $today;
        $nextState['last_alert_at'] = $now->format('Y-m-d H:i:s');
        writeJson($file, $nextState);
        return;
    }

    if ($hour >= 7 && $lastAlertDate !== $today) {
        say("Daily Attendance Reminder (7:00 AM IST)\n\nYour attendance is still below " . MIN_PERCENT . "%.\nCurrent attendance: " . number_format($p, 1) . "% ($a / $h classes)\nTo reach " . MIN_PERCENT . "%: Attend the next $needed75 consecutive classes.$daysLine");
        $nextState['last_alert_date'] = $today;
        $nextState['last_alert_at'] = $now->format('Y-m-d H:i:s');
    }
    writeJson($file, $nextState);
}

function isPeriodLogTable(array $t) {
    $dateCol = find($t['cols'], '/(^|\b)(date|attendance date|day)(\b|$)/i');
    if ($dateCol === null) return false;
    foreach ($t['cols'] as $head) {
        if (preg_match('/^\s*(?:p|period|hr|hour|h)\s*\d+\s*$/i', $head)) return true;
    }
    return false;
}

function checkChanges() {
    if (!isGlobalMonitoringEnabled() || !isStudentMonitoringEnabled()) return;
    $file = botDir() . '/snapshot.json';
    $saved = readJson($file);
    foreach (botPages() as $name => $url) {
        if (!$url) continue;
        $tables = getTables($url, true); // alerts always need fresh data
        // Re-check in case the user sent "monitor off" or admin paused/stopped the bot while this ERP fetch was in flight.
        if (!isBotOperational() || !isGlobalMonitoringEnabled() || !isStudentMonitoringEnabled()) return;
        if ($name === 'Attendance') recordHistory($tables);
        if (isset($saved[$name])) {
            $old = [];
            $seen = [];
            foreach ($saved[$name] as $t) { $id = tableId($t); $n = $seen[$id] = ($seen[$id] ?? 0) + 1; $old["$id#$n"] = $t; }
            $periodGroups = ($name === 'Attendance') ? extractChangedPeriodGroups($tables, $saved[$name]) : [];
            $summarySent = false;
            $seen = [];
            foreach ($tables as $t) {
                $id = tableId($t); $n = $seen[$id] = ($seen[$id] ?? 0) + 1;
                if ($name === 'Attendance' && $periodGroups && isPeriodLogTable($t)) {
                    // Date-wise period changes are declared cleanly via period-by-period tags (P1 Present, P2 Absent)
                    continue;
                }
                $passGroups = ($name === 'Attendance' && isAttendance($t)) ? $periodGroups : [];
                if (sendChanges($name, $t, isset($old["$id#$n"]) ? keyed($old["$id#$n"]) : [], $passGroups)) {
                    if ($passGroups) $summarySent = true;
                }
            }
            if ($name === 'Attendance' && $periodGroups && !$summarySent) {
                $overall = extractOverallAttendance($tables);
                $targetPct = getStudentTarget();
                $total = $overall ? [
                    'left' => "TOTAL  {$overall['attended']} / {$overall['held']}",
                    'right' => number_format($overall['percent'], 1) . '%',
                    'note' => need($overall['attended'], $overall['held'], $targetPct) . '.',
                    'c' => $overall['percent'] >= $targetPct ? '#16a34a' : '#dc2626',
                ] : null;
                sendPeriodTagCard('Attendance changed', 'Newly updated period status', $periodGroups, [], [], $total);
            }
            if ($name === 'Attendance') {
                recordClassSubjectDeltas($tables, $saved[$name]);
            }
        } else {
            say("$name monitoring started.");
        }
        $saved[$name] = $tables;
        writeJson($file, $saved);
        if ($name === 'Attendance') {
            checkBelow75Alert($tables);
            recordClassDateLogFromTables($tables);
        }
    }
}

// ---------- II BBA Business Analytics (253301P-253366P) Day Order & Timetable ----------
function isBbaBaRoll($roll) {
    $norm = normalizeRoll($roll);
    if (preg_match('/^2533(\d{2})P$/i', $norm, $m)) {
        $num = (int)$m[1];
        return $num >= 1 && $num <= 66;
    }
    return false;
}

function dayOrderFile() {
    return baseDir() . '/day_order_bba_ba.json';
}

function defaultBbaBaTimetable() {
    return [
        'program' => 'II BBA Business Analytics | II Year - IV Semester',
        'session' => 'Even Semester · Morning Session · 2026-2027',
        'room' => '431',
        'period_times' => [
            '8.00 - 8.50 am',
            '8.50 - 9.40 am',
            '9.40 - 10.30 am',
            '10.45 - 11.35 am',
            '11.35 - 12.25 pm',
            '12.25 - 1.15 pm',
        ],
        'timetable' => [
            '1' => [
                ['code' => '25STMIL241', 'faculty' => 'GB'],
                ['code' => '25ANMAL242', 'faculty' => 'Dr. CHJ'],
                ['code' => '25TELAL201 / 25HILAL201', 'faculty' => 'KHB / SKP'],
                ['code' => '25ANMAL241', 'faculty' => 'DV'],
                ['code' => '25STMIP241', 'faculty' => 'GB (2 periods)'],
                ['code' => '25STMIP241', 'faculty' => 'GB (2 periods)'],
            ],
            '2' => [
                ['code' => '25STMIL241', 'faculty' => 'GB'],
                ['code' => '25ANMAL242', 'faculty' => 'Dr. CHJ'],
                ['code' => 'ENGLISH (PEARSON)', 'faculty' => 'Dr. GS'],
                ['code' => '25ANMAL241', 'faculty' => 'DV'],
                ['code' => '25ANMAL243', 'faculty' => 'Dr. CHJ'],
                ['code' => '-', 'faculty' => ''],
            ],
            '3' => [
                ['code' => '25STMIL241', 'faculty' => 'GB'],
                ['code' => '25ANMAL242', 'faculty' => 'Dr. CHJ'],
                ['code' => '25ANMAL243', 'faculty' => 'Dr. CHJ'],
                ['code' => '25TELAL201 / 25HILAL201', 'faculty' => 'KHB / SKP'],
                ['code' => '25ANMAL241', 'faculty' => 'DV'],
                ['code' => '-', 'faculty' => ''],
            ],
            '4' => [
                ['code' => '25ANMAL241', 'faculty' => 'DV'],
                ['code' => '25ANMAP241', 'faculty' => 'DV (2 periods)'],
                ['code' => '25ANMAP241', 'faculty' => 'DV (2 periods)'],
                ['code' => '25STMIP241', 'faculty' => 'GB (2 periods)'],
                ['code' => '25STMIP241', 'faculty' => 'GB (2 periods)'],
                ['code' => '-', 'faculty' => ''],
            ],
            '5' => [
                ['code' => '25ANMAL242', 'faculty' => 'Dr. CHJ'],
                ['code' => '25ANMAP243', 'faculty' => 'Dr. CHJ (2 periods)'],
                ['code' => '25ANMAP243', 'faculty' => 'Dr. CHJ (2 periods)'],
                ['code' => '25TELAL201 / 25HILAL201', 'faculty' => 'KHB / SKP'],
                ['code' => '25STMIL241', 'faculty' => 'GB'],
                ['code' => '25ANMAL243', 'faculty' => 'Dr. CHJ'],
            ],
            '6' => [
                ['code' => '25ANMAP242', 'faculty' => 'Dr. CHJ (2 periods)'],
                ['code' => '25ANMAP242', 'faculty' => 'Dr. CHJ (2 periods)'],
                ['code' => '25ANMAL243', 'faculty' => 'Dr. CHJ'],
                ['code' => '25TELAL201 / 25HILAL201', 'faculty' => 'KHB / SKP'],
                ['code' => '25ANMDP241', 'faculty' => 'DV (2 periods)'],
                ['code' => '25ANMDP241', 'faculty' => 'DV (2 periods)'],
            ],
        ],
    ];
}

function loadDayOrderState() {
    $data = readJson(dayOrderFile());
    $def = defaultBbaBaTimetable();
    if (empty($data['timetable']) || !is_array($data['timetable'])) {
        $data['program'] = $def['program'];
        $data['session'] = $def['session'];
        $data['room'] = $def['room'];
        $data['period_times'] = $def['period_times'];
        $data['timetable'] = $def['timetable'];
    } else {
        if (empty($data['program'])) $data['program'] = $def['program'];
        if (empty($data['session'])) $data['session'] = $def['session'];
        if (empty($data['room'])) $data['room'] = $def['room'];
        if (empty($data['period_times']) || !is_array($data['period_times'])) $data['period_times'] = $def['period_times'];
    }
    if (!isset($data['observed_deltas']) || !is_array($data['observed_deltas'])) $data['observed_deltas'] = [];
    if (!isset($data['posted_dates']) || !is_array($data['posted_dates'])) $data['posted_dates'] = [];
    if (!isset($data['manual_no_class']) || !is_array($data['manual_no_class'])) $data['manual_no_class'] = [];
    if (!isset($data['manual_conducted']) || !is_array($data['manual_conducted'])) $data['manual_conducted'] = [];
    if (!isset($data['daily_log']) || !is_array($data['daily_log'])) $data['daily_log'] = [];
    if (!isset($data['override']) || !is_array($data['override'])) $data['override'] = null;
    return $data;
}

function currentStudentRollFromContext() {
    $hash = basename(botDir());
    $u = readJson(userFile($hash));
    return normalizeRoll($u['roll'] ?? '');
}

// Normalizes ERP subject names or codes into comparable timetable tokens.
function normalizeSubjectToken($str) {
    return strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$str));
}

function timetableCellMatchesSubject($cellCode, $subjectText) {
    $subNorm = normalizeSubjectToken($subjectText);
    if ($subNorm === '') return false;
    $parts = preg_split('#[\/,]#', (string)$cellCode);
    foreach ($parts as $p) {
        $pNorm = normalizeSubjectToken($p);
        if ($pNorm === '' || $pNorm === '-') continue;
        // Exact code substring match (e.g. 25STMIL241, 25ANMAP241, 25TELAL201)
        if (preg_match('/\b(25[A-Z]{3,6}\d{3})\b/i', $p, $m)) {
            $code = strtoupper($m[1]);
            if (strpos($subNorm, $code) !== false) return true;
        }
        if (strpos($pNorm, 'ENGLISH') !== false || strpos($pNorm, 'PEARSON') !== false) {
            if (strpos($subNorm, 'ENGLISH') !== false || strpos($subNorm, 'PEARSON') !== false || strpos($subNorm, 'ENG') !== false) return true;
        }
        if (strpos($pNorm, 'TELAL') !== false && strpos($subNorm, 'TELUGU') !== false) return true;
        if (strpos($pNorm, 'HILAL') !== false && strpos($subNorm, 'HINDI') !== false) return true;
        if (strlen($pNorm) >= 5 && (strpos($subNorm, $pNorm) !== false || strpos($pNorm, $subNorm) !== false)) return true;
    }
    return false;
}

function recordClassSubjectDeltas(array $newTables, array $oldTables) {
    $roll = currentStudentRollFromContext();
    if (!isBbaBaRoll($roll)) return;

    $oldById = [];
    $seen = [];
    foreach ($oldTables as $t) {
        if (!isAttendance($t)) continue;
        $id = tableId($t);
        $n = $seen[$id] = ($seen[$id] ?? 0) + 1;
        $oldById["$id#$n"] = keyed($t);
    }

    $deltas = [];
    $seen = [];
    foreach ($newTables as $t) {
        if (!isAttendance($t)) continue;
        $id = tableId($t);
        $n = $seen[$id] = ($seen[$id] ?? 0) + 1;
        $oldRows = $oldById["$id#$n"] ?? [];
        foreach (keyed($t) as $key => $r) {
            if (isTotal($r)) continue;
            $oldRow = $oldRows[$key] ?? null;
            if (!$oldRow) continue;
            $nowStats = stats($t, $r);
            $oldStats = stats($t, $oldRow);
            $diff = $nowStats['h'] - $oldStats['h'];
            if ($diff > 0 && trim((string)$nowStats['name']) !== '') {
                $name = trim((string)$nowStats['name']);
                $deltas[$name] = max($deltas[$name] ?? 0.0, (float)$diff);
            }
        }
    }
    if (!$deltas) return;

    $today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    updateJson(dayOrderFile(), function (array &$state) use ($today, $deltas) {
        if (!isset($state['observed_deltas'][$today]) || !is_array($state['observed_deltas'][$today])) {
            $state['observed_deltas'][$today] = [];
        }
        foreach ($deltas as $sub => $inc) {
            $prev = (float)($state['observed_deltas'][$today][$sub] ?? 0);
            $state['observed_deltas'][$today][$sub] = max($prev, $inc);
        }
        $state['posted_dates'][$today] = true;
        // Trim logs older than 60 days
        if (count($state['observed_deltas']) > 60) {
            ksort($state['observed_deltas']);
            $state['observed_deltas'] = array_slice($state['observed_deltas'], -60, 60, true);
        }
    });
}

function recordClassDateLogFromTables(array $tables) {
    $roll = currentStudentRollFromContext();
    if (!isBbaBaRoll($roll)) return;

    $foundDates = [];
    foreach ($tables as $t) {
        $dateCol = find($t['cols'], '/(^|\b)(date|attendance date|day)(\b|$)/i');
        if ($dateCol === null) continue;
        $periodCols = [];
        foreach ($t['cols'] as $i => $head) {
            if (preg_match('/^\s*(?:p|period|hr|hour|h)\s*\d+\s*$/i', $head)) $periodCols[] = $i;
        }
        foreach ($t['rows'] as $r) {
            if (isTotal($r)) continue;
            $iso = attendanceDateIso($r[$dateCol] ?? '');
            if (!$iso) continue;
            $hasAnyMark = false;
            if ($periodCols) {
                foreach ($periodCols as $pi) {
                    if (normalizePeriodStatus($r[$pi] ?? '') !== null) { $hasAnyMark = true; break; }
                }
            } else {
                $sCol = find($t['cols'], '/status|attendance|present|absent/i');
                if ($sCol !== null && normalizePeriodStatus($r[$sCol] ?? '') !== null) $hasAnyMark = true;
            }
            if ($hasAnyMark) $foundDates[$iso] = true;
        }
    }
    if (!$foundDates) return;

    updateJson(dayOrderFile(), function (array &$state) use ($foundDates) {
        if (!isset($state['posted_dates']) || !is_array($state['posted_dates'])) $state['posted_dates'] = [];
        foreach (array_keys($foundDates) as $iso) {
            $state['posted_dates'][$iso] = true;
        }
        if (count($state['posted_dates']) > 120) {
            ksort($state['posted_dates']);
            $state['posted_dates'] = array_slice($state['posted_dates'], -120, 120, true);
        }
    });
}

// Matches a date's observed subject deltas against the 6-day timetable.
function matchDayOrderFromDeltas(array $deltas, array $timetable, ?int $preferredOrder = null) {
    if (!$deltas) return null;
    $scores = [];
    $totalObserved = 0.0;
    foreach ($deltas as $cnt) $totalObserved += (float)$cnt;
    if ($totalObserved <= 0) return null;

    for ($day = 1; $day <= 6; $day++) {
        $slots = $timetable[(string)$day] ?? [];
        $matchedWeight = 0.0;
        $unmatchedWeight = 0.0;
        $matchedLabels = [];
        $usedSlotCounts = [];

        foreach ($deltas as $subject => $obsCount) {
            $obsCount = (float)$obsCount;
            $bestSlotCode = null;
            $expected = 0;
            foreach ($slots as $slot) {
                $code = trim((string)($slot['code'] ?? ''));
                if ($code === '' || $code === '-') continue;
                if (timetableCellMatchesSubject($code, $subject)) {
                    $bestSlotCode = $code;
                    $expected++;
                }
            }
            if ($expected > 0) {
                $used = (float)($usedSlotCounts[$bestSlotCode] ?? 0);
                $avail = max(0.0, $expected - $used);
                $hit = min($obsCount, $avail > 0 ? $avail : $expected);
                $matchedWeight += $hit + ($obsCount === (float)$expected ? 0.5 : 0.0);
                $usedSlotCounts[$bestSlotCode] = $used + $hit;
                $matchedLabels[] = $bestSlotCode;
            } else {
                $unmatchedWeight += $obsCount;
            }
        }
        $score = $matchedWeight * 2.0 - $unmatchedWeight * 1.5;
        if ($preferredOrder !== null && $day === $preferredOrder) $score += 0.25;
        $scores[$day] = [
            'day' => $day,
            'score' => $score,
            'matched' => array_values(array_unique($matchedLabels)),
            'unmatched' => $unmatchedWeight,
        ];
    }

    usort($scores, function ($a, $b) {
        if ($a['score'] === $b['score']) return $a['day'] <=> $b['day'];
        return $b['score'] <=> $a['score'];
    });
    $best = $scores[0];
    if ($best['score'] <= 0 || !$best['matched']) return null;
    return $best;
}

function isClassDateConducted($iso, array $state) {
    if (!empty($state['manual_no_class'][$iso])) return false;
    if (!empty($state['manual_conducted'][$iso])) return true;
    if (!empty($state['posted_dates'][$iso])) return true;
    if (!empty($state['observed_deltas'][$iso])) return true;
    return false;
}

function countClassMembersRegistered() {
    $count = 0;
    foreach (array_keys(groupedChatUsers()) as $hash) {
        $u = readJson(userFile($hash));
        if (isBbaBaRoll($u['roll'] ?? '')) $count++;
    }
    return $count;
}

// Resolves today's (or any date's) Day Order (1..6) using admin overrides, yesterday's attendance match, and no-class carry-forward.
function resolveBbaBaDayOrder($targetIso = null) {
    $ist = new DateTimeZone('Asia/Kolkata');
    $now = new DateTime('now', $ist);
    if ($targetIso === null) $targetIso = $now->format('Y-m-d');
    $state = loadDayOrderState();
    $timetable = $state['timetable'];
    $override = $state['override'];
    $yesterdayIso = (new DateTime($targetIso, $ist))->modify('-1 day')->format('Y-m-d');

    $matchYesterday = matchDayOrderFromDeltas($state['observed_deltas'][$yesterdayIso] ?? [], $timetable);
    $matchToday = matchDayOrderFromDeltas($state['observed_deltas'][$targetIso] ?? [], $timetable);

    // 1. Direct admin override for target date
    if ($override && ($override['date'] ?? '') === $targetIso && (int)($override['day_order'] ?? 0) >= 1 && (int)$override['day_order'] <= 6) {
        $d = (int)$override['day_order'];
        $yConducted = isClassDateConducted($yesterdayIso, $state);
        return [
            'configured' => true,
            'date_iso' => $targetIso,
            'date_label' => date('d M Y (D)', strtotime($targetIso)),
            'day_order' => $d,
            'next_day_order' => ($d % 6) + 1,
            'source' => 'admin',
            'source_label' => 'Set by admin',
            'yesterday_iso' => $yesterdayIso,
            'yesterday_conducted' => $yConducted,
            'yesterday_match' => $matchYesterday,
            'today_conducted' => isClassDateConducted($targetIso, $state),
            'today_match' => $matchToday,
            'periods' => $timetable[(string)$d] ?? [],
            'period_times' => $state['period_times'],
            'room' => $state['room'],
            'program' => $state['program'],
            'session' => $state['session'],
            'class_count' => countClassMembersRegistered(),
            'note' => 'Admin override active for ' . date('d M Y', strtotime($targetIso)) . '. Next class day continues with Day ' . (($d % 6) + 1) . '.',
        ];
    }

    // 2. Walk forward from admin override anchor (if before target date), skipping non-conducted days
    $anchorDate = null;
    $anchorOrder = null;
    $anchorSource = 'sequence';
    if ($override && !empty($override['date']) && strcmp($override['date'], $targetIso) < 0) {
        $anchorDate = $override['date'];
        $anchorOrder = (int)$override['day_order'];
        $anchorSource = 'admin_sequence';
    }

    // If a more recent past date had a confident attendance match against the timetable, refine anchor
    $allMatchedDates = array_keys($state['observed_deltas']);
    sort($allMatchedDates);
    foreach (array_reverse($allMatchedDates) as $dIso) {
        if (strcmp($dIso, $targetIso) >= 0) continue;
        if ($anchorDate !== null && strcmp($dIso, $anchorDate) <= 0) break;
        $m = matchDayOrderFromDeltas($state['observed_deltas'][$dIso] ?? [], $timetable);
        if ($m !== null && count($m['matched']) >= 2) {
            $anchorDate = $dIso;
            $anchorOrder = (int)$m['day'];
            $anchorSource = ($dIso === $yesterdayIso) ? 'matched_yesterday' : 'matched_history';
            break;
        }
    }

    if ($anchorDate !== null && $anchorOrder >= 1 && $anchorOrder <= 6) {
        $curOrder = $anchorOrder;
        $cursor = (new DateTime($anchorDate, $ist))->modify('+1 day');
        $targetDt = new DateTime($targetIso, $ist);
        $lastConductedIso = isClassDateConducted($anchorDate, $state) ? $anchorDate : null;
        $skippedDays = 0;

        // Advance order only when a previous day actually had classes conducted
        while ($cursor <= $targetDt) {
            $prevIso = (clone $cursor)->modify('-1 day')->format('Y-m-d');
            if (isClassDateConducted($prevIso, $state)) {
                $curOrder = ($curOrder % 6) + 1;
                $lastConductedIso = $prevIso;
            } else {
                $skippedDays++;
            }
            $cursor->modify('+1 day');
        }

        $yConducted = isClassDateConducted($yesterdayIso, $state);
        $source = $anchorSource;
        if ($anchorSource === 'matched_yesterday') {
            $sourceLabel = 'Matched from yesterday (Day ' . $anchorOrder . ')';
        } elseif (!$yConducted) {
            $source = 'carried';
            $sourceLabel = 'Carried forward (no classes on ' . date('d M', strtotime($yesterdayIso)) . ')';
        } elseif ($anchorSource === 'admin_sequence') {
            $sourceLabel = 'Continuing from admin Day ' . $anchorOrder . ' (' . date('d M', strtotime($anchorDate)) . ')';
        } else {
            $sourceLabel = 'Auto-sequence from ' . date('d M', strtotime($anchorDate)) . ' (Day ' . $anchorOrder . ')';
        }

        // If target date itself has NO classes conducted (holiday/Sunday) and admin hasn't overridden it
        $todayConducted = isClassDateConducted($targetIso, $state);
        $noteParts = [];
        if ($lastConductedIso) $noteParts[] = 'Last class day: ' . date('d M', strtotime($lastConductedIso));
        if ($skippedDays > 0) $noteParts[] = $skippedDays . ' non-class day(s) carried forward';
        if (!$todayConducted) $noteParts[] = 'No attendance posted yet today';

        return [
            'configured' => true,
            'date_iso' => $targetIso,
            'date_label' => date('d M Y (D)', strtotime($targetIso)),
            'day_order' => $curOrder,
            'next_day_order' => ($curOrder % 6) + 1,
            'source' => $source,
            'source_label' => $sourceLabel,
            'yesterday_iso' => $yesterdayIso,
            'yesterday_conducted' => $yConducted,
            'yesterday_match' => $matchYesterday,
            'today_conducted' => $todayConducted,
            'today_match' => $matchToday,
            'periods' => $timetable[(string)$curOrder] ?? [],
            'period_times' => $state['period_times'],
            'room' => $state['room'],
            'program' => $state['program'],
            'session' => $state['session'],
            'class_count' => countClassMembersRegistered(),
            'note' => implode(' · ', $noteParts) ?: ('Next class day: Day ' . (($curOrder % 6) + 1)),
        ];
    }

    // 3. Fallback: match directly from today's posted attendance deltas if no prior anchor exists yet
    if ($matchToday !== null) {
        $d = (int)$matchToday['day'];
        return [
            'configured' => true,
            'date_iso' => $targetIso,
            'date_label' => date('d M Y (D)', strtotime($targetIso)),
            'day_order' => $d,
            'next_day_order' => ($d % 6) + 1,
            'source' => 'matched_today',
            'source_label' => 'Auto-matched from today\'s class attendance',
            'yesterday_iso' => $yesterdayIso,
            'yesterday_conducted' => isClassDateConducted($yesterdayIso, $state),
            'yesterday_match' => $matchYesterday,
            'today_conducted' => true,
            'today_match' => $matchToday,
            'periods' => $timetable[(string)$d] ?? [],
            'period_times' => $state['period_times'],
            'room' => $state['room'],
            'program' => $state['program'],
            'session' => $state['session'],
            'class_count' => countClassMembersRegistered(),
            'note' => 'Matched: ' . implode(', ', $matchToday['matched']),
        ];
    }

    return [
        'configured' => false,
        'date_iso' => $targetIso,
        'date_label' => date('d M Y (D)', strtotime($targetIso)),
        'day_order' => null,
        'next_day_order' => null,
        'source' => 'unset',
        'source_label' => 'Awaiting first anchor',
        'yesterday_iso' => $yesterdayIso,
        'yesterday_conducted' => isClassDateConducted($yesterdayIso, $state),
        'yesterday_match' => null,
        'today_conducted' => isClassDateConducted($targetIso, $state),
        'today_match' => null,
        'periods' => [],
        'period_times' => $state['period_times'],
        'room' => $state['room'],
        'program' => $state['program'],
        'session' => $state['session'],
        'class_count' => countClassMembersRegistered(),
        'note' => 'Admin can set today\'s Day Order once with /admin dayorder set 4 (or from the web console).',
    ];
}

// Computes how many continuous class days (counting from today) are needed
// to reach the target percentage using the II BBA BA timetable and active Day Order sequence.
function consecutiveDaysNeededFromTimetable($classesNeeded, $roll = '') {
    $classesNeeded = (int)$classesNeeded;
    if ($classesNeeded <= 0) return null;
    if ($roll !== '' && !isBbaBaRoll($roll)) return null;

    $resolved = resolveBbaBaDayOrder();
    if (empty($resolved['configured']) || empty($resolved['day_order'])) return null;

    $state = loadDayOrderState();
    $perDay = [];
    $cycleTotal = 0;
    for ($d = 1; $d <= 6; $d++) {
        $cnt = 0;
        foreach (($state['timetable'][(string)$d] ?? []) as $slot) {
            $code = trim((string)($slot['code'] ?? '-'));
            if ($code !== '' && $code !== '-' && strcasecmp($code, 'Free') !== 0) $cnt++;
        }
        $perDay[$d] = $cnt;
        $cycleTotal += $cnt;
    }
    if ($cycleTotal <= 0) return null;

    $ist = new DateTimeZone('Asia/Kolkata');
    $now = new DateTime('now', $ist);
    $todayIso = $now->format('Y-m-d');
    $manualNoClass = is_array($state['manual_no_class'] ?? null) ? $state['manual_no_class'] : [];
    $source = (string)($resolved['source'] ?? '');
    $startDayOrder = (int)$resolved['day_order'];

    // Start counting classes and days from today (skipping Sunday unless admin_override, and any manual no-class date).
    $curDate = clone $now;
    $curOrder = $startDayOrder;
    $accum = 0;
    $days = 0;
    $startDateIso = null;
    $endDateIso = $curDate->format('Y-m-d');
    $lastDayOrder = $curOrder;

    while ($accum < $classesNeeded && $days < 365) {
        $iso = $curDate->format('Y-m-d');
        $isSunday = ((int)$curDate->format('N') === 7);
        $skipSunday = $isSunday && !($iso === $todayIso && $source === 'admin_override');
        if ($skipSunday || !empty($manualNoClass[$iso])) {
            $curDate->modify('+1 day');
            continue;
        }
        if ($startDateIso === null) $startDateIso = $iso;
        $accum += $perDay[$curOrder] ?? 0;
        $days++;
        $lastDayOrder = $curOrder;
        $endDateIso = $iso;
        if ($accum >= $classesNeeded) break;
        $curOrder = ($curOrder % 6) + 1;
        $curDate->modify('+1 day');
    }

    if ($days <= 0 || $accum < $classesNeeded) return null;
    $endLabel = (new DateTime($endDateIso, $ist))->format('d M');
    $dayWord = $days === 1 ? 'day' : 'days';
    return [
        'days' => $days,
        'start_day_order' => $startDayOrder,
        'end_day_order' => $lastDayOrder,
        'start_date' => $startDateIso,
        'end_date' => $endDateIso,
        'end_date_label' => $endLabel,
        'total_classes' => $accum,
        'short_label' => "$days $dayWord (from DO$startDayOrder, by $endLabel)",
    ];
}

function stripCmdBrackets($s) {
    return trim((string)$s, " \t\n\r\0\x0B<>[]\"'");
}

function timetableCellPalette($code) {
    $u = strtoupper(trim((string)$code));
    if ($u === '' || $u === '-' || $u === 'FREE') {
        return ['bg' => '#f8fafc', 'border' => '#cbd5e1', 'fg' => '#94a3b8', 'sub' => '#94a3b8', 'free' => true];
    }
    if (strpos($u, '25STMIL241') !== false) return ['bg' => '#fef3c7', 'border' => '#f59e0b', 'fg' => '#78350f', 'sub' => '#92400e', 'free' => false];
    if (strpos($u, '25STMIP241') !== false) return ['bg' => '#ede9fe', 'border' => '#8b5cf6', 'fg' => '#4c1d95', 'sub' => '#5b21b6', 'free' => false];
    if (strpos($u, '25ANMAL242') !== false || strpos($u, '25ANMAP242') !== false) return ['bg' => '#dcfce7', 'border' => '#22c55e', 'fg' => '#14532d', 'sub' => '#166534', 'free' => false];
    if (strpos($u, '25TELAL') !== false || strpos($u, '25HILAL') !== false) return ['bg' => '#fce7f3', 'border' => '#ec4899', 'fg' => '#831843', 'sub' => '#9d174d', 'free' => false];
    if (strpos($u, '25ANMAL241') !== false) return ['bg' => '#dbeafe', 'border' => '#3b82f6', 'fg' => '#1e3a8a', 'sub' => '#1d4ed8', 'free' => false];
    if (strpos($u, 'ENGLISH') !== false || strpos($u, 'PEARSON') !== false) return ['bg' => '#ccfbf1', 'border' => '#14b8a6', 'fg' => '#134e4a', 'sub' => '#0f766e', 'free' => false];
    if (strpos($u, '25ANMDP241') !== false) return ['bg' => '#fee2e2', 'border' => '#ef4444', 'fg' => '#7f1d1d', 'sub' => '#991b1b', 'free' => false];
    if (strpos($u, '25ANMAL243') !== false || strpos($u, '25ANMAP241') !== false || strpos($u, '25ANMAP243') !== false) return ['bg' => '#ffedd5', 'border' => '#f97316', 'fg' => '#7c2d12', 'sub' => '#9a3412', 'free' => false];
    return ['bg' => '#e0e7ff', 'border' => '#6366f1', 'fg' => '#1e1b4b', 'sub' => '#3730a3', 'free' => false];
}

// Renders full 6-day color-coded II BBA BA timetable image modeled after the college timetable sheet.
function sendTimetableCard(?int $highlightDay = null, ?array $resolved = null) {
    $state = loadDayOrderState();
    $room = (string)($state['room'] ?? '431');
    $program = (string)($state['program'] ?? 'II BBA Business Analytics | II Year - IV Semester');
    $session = (string)($state['session'] ?? 'Even Semester · Morning Session · 2026-2027');
    $periodTimes = $state['period_times'] ?? [];
    $tt = $state['timetable'] ?? [];

    if (!canDraw()) {
        $txt = "II BBA BA TIMETABLE (Room $room)\n$program\n$session\n";
        for ($d = 1; $d <= 6; $d++) {
            $mark = ($highlightDay === $d) ? ' [TODAY]' : '';
            $items = [];
            foreach ($tt[(string)$d] ?? [] as $idx => $slot) {
                $c = trim((string)($slot['code'] ?? '-'));
                $items[] = 'P' . ($idx + 1) . ': ' . ($c === '' || $c === '-' ? 'Free' : $c);
            }
            $txt .= "\nDay $d$mark: " . implode(' | ', $items);
        }
        say($txt);
        return true;
    }

    $W = 1280;
    $H = 698;
    $im = canvas($W, $H, '#eef2f7');

    // Top college navy header + gold rule
    box($im, 0, 0, $W, 114, '#0f2547');
    box($im, 0, 114, $W, 118, '#eab308');
    text($im, $W / 2, 28, 'P.B. SIDDHARTHA COLLEGE OF ARTS & SCIENCE', 23, '#ffffff', true, 'm');
    text($im, $W / 2, 57, strtoupper($session), 12, '#cbd5e1', false, 'm');
    $pillText = strtoupper($program);
    $pillW = max(360, width($pillText, 12, true) + 46);
    box($im, ($W - $pillW) / 2, 74, ($W + $pillW) / 2, 102, '#facc15', 14);
    text($im, $W / 2, 88, $pillText, 12, '#0f2547', true, 'm');

    // White sheet container
    box($im, 20, 132, $W - 20, $H - 42, '#cbd5e1', 16);
    box($im, 22, 134, $W - 22, $H - 44, '#ffffff', 14);

    $xStart = 38;
    $dayW = 110;
    $roomW = 78;
    $gap = 6;
    $pW = 162;
    $headY = 152;
    $headH = 48;
    $romans = ['I', 'II', 'III', 'IV', 'V', 'VI'];

    // Header pills
    box($im, $xStart, $headY, $xStart + $dayW, $headY + $headH, '#1d4380', 8);
    text($im, $xStart + $dayW / 2, $headY + $headH / 2, 'DAY', 13, '#ffffff', true, 'm');

    $rx = $xStart + $dayW + $gap;
    box($im, $rx, $headY, $rx + $roomW, $headY + $headH, '#1d4380', 8);
    text($im, $rx + $roomW / 2, $headY + $headH / 2, 'ROOM NO.', 11, '#ffffff', true, 'm');

    $px0 = $rx + $roomW + $gap;
    for ($p = 0; $p < 6; $p++) {
        $cx = $px0 + $p * ($pW + $gap);
        box($im, $cx, $headY, $cx + $pW, $headY + $headH, '#1d4380', 8);
        text($im, $cx + $pW / 2, $headY + 17, $romans[$p] . ' HOUR', 12, '#ffffff', true, 'm');
        $tm = trim((string)($periodTimes[$p] ?? ''));
        if ($tm !== '') text($im, $cx + $pW / 2, $headY + 35, $tm, 10, '#dbeafe', false, 'm');
    }

    // 6 Day rows with horizontal merging for consecutive identical periods
    $rowY = $headY + $headH + 10;
    $rowH = 64;
    $rowGap = 8;

    for ($d = 1; $d <= 6; $d++) {
        $y = $rowY + ($d - 1) * ($rowH + $rowGap);
        $isToday = ($highlightDay === $d);
        if ($isToday) {
            box($im, $xStart - 5, $y - 4, $xStart + $dayW + $gap + $roomW + $gap + 6 * $pW + 5 * $gap + 5, $y + $rowH + 4, '#facc15', 11);
        }

        // DAY badge
        box($im, $xStart, $y, $xStart + $dayW, $y + $rowH, '#0f2547', 8);
        if ($isToday) {
            text($im, $xStart + $dayW / 2, $y + 24, "DAY $d", 15, '#facc15', true, 'm');
            text($im, $xStart + $dayW / 2, $y + 45, 'TODAY', 10, '#ffffff', true, 'm');
        } else {
            text($im, $xStart + $dayW / 2, $y + $rowH / 2, "DAY $d", 14, '#ffffff', true, 'm');
        }

        // ROOM pill
        box($im, $rx, $y, $rx + $roomW, $y + $rowH, '#e2edfb', 8);
        text($im, $rx + $roomW / 2, $y + $rowH / 2, $room, 16, '#0f2547', true, 'm');

        // Merged period slots
        $slots = $tt[(string)$d] ?? [];
        $p = 0;
        while ($p < 6) {
            $slot = $slots[$p] ?? ['code' => '-', 'faculty' => ''];
            $code = trim((string)($slot['code'] ?? '-'));
            $faculty = trim((string)($slot['faculty'] ?? ''));
            if ($code === '') $code = '-';
            $isFree = ($code === '-');

            $span = 1;
            if (!$isFree) {
                while ($p + $span < 6) {
                    $nxt = $slots[$p + $span] ?? ['code' => '-', 'faculty' => ''];
                    $nCode = trim((string)($nxt['code'] ?? '-'));
                    $nFac = trim((string)($nxt['faculty'] ?? ''));
                    if (strcasecmp($nCode, $code) === 0 && strcasecmp($nFac, $faculty) === 0) {
                        $span++;
                    } else {
                        break;
                    }
                }
            }

            $cx1 = $px0 + $p * ($pW + $gap);
            $cellW = $span * $pW + ($span - 1) * $gap;
            $cx2 = $cx1 + $cellW;
            $pal = timetableCellPalette($code);

            box($im, $cx1, $y, $cx2, $y + $rowH, $pal['border'], 8);
            box($im, $cx1 + 2, $y + 2, $cx2 - 2, $y + $rowH - 2, $pal['bg'], 7);

            if ($isFree) {
                text($im, ($cx1 + $cx2) / 2, $y + $rowH / 2, '—', 20, $pal['fg'], true, 'm');
            } else {
                $codeLines = array_slice(fit($code, $cellW - 18, $span > 1 ? 13 : 12), 0, 2);
                $facLabel = $faculty;
                if ($span > 1 && $facLabel !== '' && stripos($facLabel, 'period') === false) {
                    $facLabel .= " ($span periods)";
                }
                if (count($codeLines) === 1) {
                    text($im, ($cx1 + $cx2) / 2, $facLabel !== '' ? $y + 23 : $y + $rowH / 2, $codeLines[0], $span > 1 ? 13 : 12, $pal['fg'], true, 'm');
                    if ($facLabel !== '') {
                        $fLine = fit($facLabel, $cellW - 18, 10)[0];
                        text($im, ($cx1 + $cx2) / 2, $y + 44, $fLine, 10, $pal['sub'], false, 'm');
                    }
                } else {
                    text($im, ($cx1 + $cx2) / 2, $y + 18, $codeLines[0], 11, $pal['fg'], true, 'm');
                    text($im, ($cx1 + $cx2) / 2, $y + 34, $codeLines[1], 11, $pal['fg'], true, 'm');
                    if ($facLabel !== '') {
                        $fLine = fit($facLabel, $cellW - 18, 9)[0];
                        text($im, ($cx1 + $cx2) / 2, $y + 51, $fLine, 9, $pal['sub'], false, 'm');
                    }
                }
            }
            $p += $span;
        }
    }

    // Footer
    text($im, 34, $H - 22, "Room $room  •  II BBA BA (253301P–253366P)  •  Send 'day order' for today's schedule", 11, '#475569', false, 'l');
    $rightFoot = $highlightDay
        ? "Today's Day Order: DAY $highlightDay" . (!empty($resolved['date_label']) ? " ({$resolved['date_label']})" : '')
        : 'PBSCERP Bot • Even Semester Timetable';
    text($im, $W - 34, $H - 22, $rightFoot, 11, '#0f2547', true, 'r');

    sendImage($im);
    imagedestroy($im);
    return true;
}

// Renders Day Order card styled with the college navy/gold header and color-coded subject palette.
function sendDayOrderCard(?array $resolved = null) {
    if ($resolved === null) $resolved = resolveBbaBaDayOrder();
    if (empty($resolved['configured']) || empty($resolved['day_order'])) {
        say("Day Order is not set yet.\n\nNo attendance match from yesterday was found and no starting Day Order has been configured. Please ask @ChanduAkoju01 to set it using:\n/admin dayorder set 4");
        return false;
    }

    $d = (int)$resolved['day_order'];
    $periodTimes = $resolved['period_times'] ?? [];
    $periods = $resolved['periods'] ?? [];

    if (!canDraw()) {
        $text = "DAY ORDER $d / 6 — {$resolved['date_label']}\n{$resolved['program']} | Room {$resolved['room']}\n{$resolved['source_label']}\n";
        foreach ($periods as $idx => $slot) {
            $code = trim((string)($slot['code'] ?? '-'));
            $fac = trim((string)preg_replace('/\s*\(\d+\s*periods?\)/i', '', (string)($slot['faculty'] ?? '')));
            $isFree = ($code === '' || $code === '-');
            $text .= "\nP" . ($idx + 1) . ' (' . ($periodTimes[$idx] ?? '') . '): ' . ($isFree ? 'Free' : $code . ($fac !== '' ? " - $fac" : ''));
        }
        $text .= "\n\nNext class day: Day {$resolved['next_day_order']}";
        say($text);
        return true;
    }

    $W = 960;
    $rowH = 68;
    $rowGap = 10;
    $startY = 186;
    $H = $startY + 6 * ($rowH + $rowGap) + 92;
    $im = canvas($W, $H, '#eef2f7');

    // Navy Header + Gold Accent
    box($im, 0, 0, $W, 126, '#0f2547');
    box($im, 0, 126, $W, 130, '#eab308');
    text($im, 38, 44, "DAY ORDER $d / 6", 34, '#ffffff', true, 'l');
    text($im, 38, 86, "{$resolved['date_label']}  •  {$resolved['program']}", 14, '#cbd5e1', false, 'l');

    // Right gold room pill
    box($im, $W - 188, 34, $W - 38, 92, '#facc15', 14);
    text($im, $W - 113, 52, 'ROOM NO.', 11, '#0f2547', true, 'm');
    text($im, $W - 113, 76, (string)$resolved['room'], 24, '#0f2547', true, 'm');

    // Status sub-bar
    box($im, 28, 144, $W - 28, 174, '#dbeafe', 8);
    text($im, 44, 159, (string)($resolved['source_label'] ?? ''), 12, '#1e3a8a', true, 'l');
    text($im, $W - 44, 159, 'Next class day: Day ' . (int)($resolved['next_day_order'] ?? ($d % 6 + 1)), 12, '#1e3a8a', true, 'r');

    // Period cards
    foreach ($periods as $idx => $slot) {
        $y = $startY + $idx * ($rowH + $rowGap);
        $pNum = 'P' . ($idx + 1);
        $tm = trim((string)($periodTimes[$idx] ?? ''));
        $code = trim((string)($slot['code'] ?? '-'));
        $faculty = trim((string)preg_replace('/\s*\(\d+\s*periods?\)/i', '', (string)($slot['faculty'] ?? '')));
        if ($code === '') $code = '-';
        $isFree = ($code === '-');
        $pal = timetableCellPalette($code);

        // Period badge
        box($im, 28, $y, 198, $y + $rowH, '#0f2547', 10);
        text($im, 113, $y + 24, $pNum, 20, '#facc15', true, 'm');
        text($im, 113, $y + 47, $tm, 11, '#cbd5e1', false, 'm');

        // Color-coded subject card
        box($im, 210, $y, $W - 28, $y + $rowH, $pal['border'], 10);
        box($im, 212, $y + 2, $W - 30, $y + $rowH - 2, $pal['bg'], 9);
        if ($isFree) {
            text($im, 238, $y + $rowH / 2, 'Free Period', 18, $pal['fg'], true, 'l');
            text($im, $W - 48, $y + $rowH / 2, '—', 22, $pal['fg'], true, 'r');
        } else {
            $cFit = fit($code, 470, 18)[0];
            text($im, 238, $y + $rowH / 2, $cFit, 18, $pal['fg'], true, 'l');
            if ($faculty !== '') {
                $fFit = fit($faculty, 220, 14)[0];
                text($im, $W - 48, $y + $rowH / 2, $fFit, 14, $pal['sub'], true, 'r');
            }
        }
    }

    // Bottom footer bar
    $fy = $startY + 6 * ($rowH + $rowGap) + 6;
    box($im, 28, $fy, $W - 28, $fy + 62, '#0f2547', 12);
    text($im, 48, $fy + 24, "DAY ORDER $d ACTIVE  •  ROOM {$resolved['room']}", 15, '#facc15', true, 'l');
    text($im, 48, $fy + 45, "Sequence continues automatically on next conducted class day", 11, '#cbd5e1', false, 'l');
    text($im, $W - 48, $fy + 31, "Send 'timetable' for full chart", 12, '#ffffff', true, 'r');

    sendImage($im);
    imagedestroy($im);
    return true;
}

function buildDayOrderAdminPayload() {
    $state = loadDayOrderState();
    $resolved = resolveBbaBaDayOrder();
    $ist = new DateTimeZone('Asia/Kolkata');
    $today = new DateTime('now', $ist);
    $recent = [];
    for ($i = 0; $i < 10; $i++) {
        $d = (clone $today)->modify("-$i days")->format('Y-m-d');
        $deltas = $state['observed_deltas'][$d] ?? [];
        $matched = $deltas ? matchDayOrderFromDeltas($deltas, $state['timetable']) : null;
        $conducted = isClassDateConducted($d, $state);
        $isOverride = ($state['override'] && ($state['override']['date'] ?? '') === $d);
        $recent[] = [
            'date' => $d,
            'conducted' => $conducted,
            'manual_no_class' => !empty($state['manual_no_class'][$d]),
            'manual_conducted' => !empty($state['manual_conducted'][$d]),
            'override_day_order' => $isOverride ? (int)$state['override']['day_order'] : null,
            'matched_day_order' => $matched ? (int)$matched['day'] : null,
            'matched_subjects' => $matched ? $matched['matched'] : [],
            'observed_count' => count($deltas),
        ];
    }
    return [
        'resolved' => $resolved,
        'config' => [
            'program' => $state['program'],
            'session' => $state['session'],
            'room' => $state['room'],
            'period_times' => $state['period_times'],
            'timetable' => $state['timetable'],
            'override' => $state['override'],
        ],
        'recent_log' => $recent,
        'class_count' => countClassMembersRegistered(),
    ];
}

function applyDayOrderMutation(array $input) {
    $op = strtolower(trim((string)($input['op'] ?? '')));
    $ist = new DateTimeZone('Asia/Kolkata');
    $today = (new DateTime('now', $ist))->format('Y-m-d');
    $validDate = function ($val) use ($today) {
        $d = stripCmdBrackets($val);
        if ($d === '') return $today;
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new InvalidArgumentException('Date must be a valid YYYY-MM-DD date (example: 2026-12-23).');
        }
        return $d;
    };

    if ($op === 'set_day_order') {
        $dayOrder = (int)stripCmdBrackets($input['day_order'] ?? 0);
        if ($dayOrder < 1 || $dayOrder > 6) throw new InvalidArgumentException("Day Order must be between 1 and 6.\nExample: /admin dayorder set 4");
        $date = $validDate($input['date'] ?? '');
        updateJson(dayOrderFile(), function (array &$s) use ($dayOrder, $date) {
            $s['override'] = [
                'date' => $date,
                'day_order' => $dayOrder,
                'set_by' => 'admin',
                'set_at' => indiaNow(),
            ];
            unset($s['manual_no_class'][$date]);
        });
        return ['message' => "Day Order set to Day $dayOrder for $date."];
    }

    if ($op === 'clear_override') {
        updateJson(dayOrderFile(), function (array &$s) {
            $s['override'] = null;
        });
        return ['message' => 'Admin Day Order override cleared.'];
    }

    if ($op === 'mark_no_class') {
        $date = $validDate($input['date'] ?? '');
        $conducted = !empty($input['conducted']);
        updateJson(dayOrderFile(), function (array &$s) use ($date, $conducted) {
            if ($conducted) {
                $s['manual_conducted'][$date] = true;
                unset($s['manual_no_class'][$date]);
            } else {
                $s['manual_no_class'][$date] = true;
                unset($s['manual_conducted'][$date]);
            }
        });
        return ['message' => $conducted ? "Marked $date as classes conducted." : "Marked $date as no classes (Day Order will carry forward)."];
    }

    if ($op === 'update_period') {
        $day = (int)($input['day'] ?? 0);
        $period = (int)($input['period'] ?? 0);
        if ($day < 1 || $day > 6 || $period < 1 || $period > 6) throw new InvalidArgumentException("Day and period must be between 1 and 6.\nExample: /admin timetable set 1 1 25STMIL241 | GB");
        $code = trim(substr(preg_replace('/[\r\n\t]+/', ' ', (string)($input['code'] ?? '-')), 0, 80));
        $faculty = trim(substr(preg_replace('/[\r\n\t]+/', ' ', (string)($input['faculty'] ?? '')), 0, 60));
        if ($code === '') $code = '-';
        if ($code === '-') $faculty = '';
        updateJson(dayOrderFile(), function (array &$s) use ($day, $period, $code, $faculty) {
            $def = defaultBbaBaTimetable();
            if (empty($s['timetable']) || !is_array($s['timetable'])) $s['timetable'] = $def['timetable'];
            $s['timetable'][(string)$day][$period - 1] = ['code' => $code, 'faculty' => $faculty];
        });
        return ['message' => "Updated Day $day P$period."];
    }

    if ($op === 'update_timetable') {
        $tt = $input['timetable'] ?? null;
        if (!is_array($tt)) throw new Exception('Timetable payload is required.');
        $cleanTt = [];
        for ($d = 1; $d <= 6; $d++) {
            $row = $tt[(string)$d] ?? null;
            if (!is_array($row) || count($row) !== 6) throw new Exception("Day $d must have exactly 6 periods.");
            $cleanRow = [];
            for ($p = 0; $p < 6; $p++) {
                $slot = $row[$p] ?? [];
                $code = trim(substr(preg_replace('/[\r\n\t]+/', ' ', (string)($slot['code'] ?? '-')), 0, 80));
                $faculty = trim(substr(preg_replace('/[\r\n\t]+/', ' ', (string)($slot['faculty'] ?? '')), 0, 60));
                if ($code === '') $code = '-';
                if ($code === '-') $faculty = '';
                $cleanRow[] = ['code' => $code, 'faculty' => $faculty];
            }
            $cleanTt[(string)$d] = $cleanRow;
        }
        $room = isset($input['room']) ? trim(substr(preg_replace('/[\r\n\t]+/', ' ', (string)$input['room']), 0, 20)) : null;
        $program = isset($input['program']) ? trim(substr(preg_replace('/[\r\n\t]+/', ' ', (string)$input['program']), 0, 100)) : null;
        updateJson(dayOrderFile(), function (array &$s) use ($cleanTt, $room, $program) {
            $s['timetable'] = $cleanTt;
            if ($room !== null && $room !== '') $s['room'] = $room;
            if ($program !== null && $program !== '') $s['program'] = $program;
        });
        return ['message' => 'Timetable saved successfully.'];
    }

    if ($op === 'reset_timetable') {
        $def = defaultBbaBaTimetable();
        updateJson(dayOrderFile(), function (array &$s) use ($def) {
            $s['program'] = $def['program'];
            $s['session'] = $def['session'];
            $s['room'] = $def['room'];
            $s['period_times'] = $def['period_times'];
            $s['timetable'] = $def['timetable'];
        });
        return ['message' => 'Timetable restored to default II BBA BA Even Semester 2026-2027.'];
    }

    throw new Exception('Unknown day order operation.');
}

// ---------- multi-student registration and routing ----------
function baseDir() { return BOT_DIR; }
function readJson($path) {
    $data = json_decode((string)@file_get_contents($path), true);
    return is_array($data) ? $data : [];
}
function writeJson($path, array $data, $pretty = true) {
    $dir = dirname($path);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $flags = ($pretty ? JSON_PRETTY_PRINT : 0) | JSON_UNESCAPED_UNICODE;
    $tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(3)) . '.tmp';
    file_put_contents($tmp, json_encode($data, $flags), LOCK_EX);
    rename($tmp, $path);
}
function updateJson($path, callable $mutator) {
    $dir = dirname($path);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    $lock = fopen($path . '.lock', 'c');
    if (!$lock) throw new Exception('Could not lock storage file.');
    try {
        flock($lock, LOCK_EX);
        $data = readJson($path);
        $mutator($data);
        writeJson($path, $data);
        return $data;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function indiaNow() {
    return (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d H:i:s');
}
function telegramProfile(array $from) {
    $name = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
    return [
        'telegram_username' => isset($from['username']) ? '@' . ltrim($from['username'], '@') : '(no username)',
        'telegram_name' => $name !== '' ? $name : '(not provided)',
    ];
}
function adminMetaFile() { return baseDir() . '/admin_meta.json'; }
function adminViewFile() { return baseDir() . '/admin_view.json'; }
function isAdminUsername($username) {
    return strtolower(ltrim(trim((string)$username), '@')) === 'chanduakoju01';
}
function isAdmin(array $from) {
    return isAdminUsername($from['username'] ?? '');
}
function captureAdminChat($chat, array $from) {
    if (!isAdmin($from) || (int)$chat <= 0) return;
    $chatKey = (string)$chat;
    $metaFile = adminMetaFile();
    $existing = readJson($metaFile);
    if (($existing['chat_id'] ?? '') === $chatKey && isset($existing['chat_ids'][$chatKey]) && is_file($metaFile) && (time() - (int)@filemtime($metaFile)) < 300) {
        return;
    }
    updateJson($metaFile, function (array &$meta) use ($chatKey) {
        $meta['chat_id'] = $chatKey;
        if (!isset($meta['chat_ids']) || !is_array($meta['chat_ids'])) $meta['chat_ids'] = [];
        $meta['chat_ids'][$chatKey] = indiaNow();
    });
}
function adminChatIds() {
    $ids = [];
    $meta = readJson(adminMetaFile());
    if (!empty($meta['chat_id'])) $ids[] = (string)$meta['chat_id'];
    if (is_array($meta['chat_ids'] ?? null)) {
        foreach (array_keys($meta['chat_ids']) as $cid) $ids[] = (string)$cid;
    }
    if (defined('ADMIN_CHAT_ID') && ADMIN_CHAT_ID !== '') $ids[] = (string)ADMIN_CHAT_ID;
    if (!$ids && defined('TELEGRAM_CHAT_ID') && TELEGRAM_CHAT_ID !== '') $ids[] = (string)TELEGRAM_CHAT_ID;
    return array_values(array_unique(array_filter($ids, function ($v) { return trim($v) !== ''; })));
}
function isAdminChatId($chat) {
    $chatKey = (string)$chat;
    if ($chatKey === '') return false;
    $meta = readJson(adminMetaFile());
    if (!empty($meta['chat_id']) && (string)$meta['chat_id'] === $chatKey) return true;
    if (isset($meta['chat_ids'][$chatKey])) return true;
    if (defined('ADMIN_CHAT_ID') && (string)ADMIN_CHAT_ID === $chatKey) return true;
    return false;
}
function getAdminView($chat) {
    $views = readJson(adminViewFile());
    $hash = $views[(string)$chat] ?? null;
    return (is_string($hash) && $hash !== '') ? $hash : null;
}
function setAdminView($chat, $hash) {
    $chatKey = (string)$chat;
    updateJson(adminViewFile(), function (array &$views) use ($chatKey, $hash) {
        $views[$chatKey] = (string)$hash;
    });
}
function clearAdminView($chat) {
    $chatKey = (string)$chat;
    updateJson(adminViewFile(), function (array &$views) use ($chatKey) {
        unset($views[$chatKey]);
    });
}
function scrubAdminFromStudentArray(array $u) {
    $cleanLinks = [];
    if (is_array($u['linked_chats'] ?? null)) {
        foreach ($u['linked_chats'] as $cid => $meta) {
            if (isAdminChatId($cid) || isAdminUsername($meta['telegram_username'] ?? '')) continue;
            $cleanLinks[(string)$cid] = $meta;
        }
    }
    $u['linked_chats'] = $cleanLinks;
    if (isAdminUsername($u['telegram_username'] ?? '') || isAdminChatId($u['telegram_chat_id'] ?? '')) {
        $latest = null;
        foreach ($cleanLinks as $cid => $meta) {
            if ($latest === null || strcmp($meta['last_activity_at'] ?? '', $latest['last_activity_at'] ?? '') >= 0) {
                $latest = $meta;
            }
        }
        $u['telegram_chat_id'] = $latest['telegram_chat_id'] ?? '';
        $u['telegram_username'] = $latest['telegram_username'] ?? '(not captured)';
        $u['telegram_name'] = $latest['telegram_name'] ?? '(not captured)';
        $u['logged_in_at'] = $latest['logged_in_at'] ?? '';
        $u['last_activity_at'] = $latest['last_activity_at'] ?? '';
        $totalLogins = 0;
        foreach ($cleanLinks as $meta) $totalLogins += (int)($meta['login_count'] ?? 0);
        $u['login_count'] = $totalLogins;
    }
    return $u;
}
function purgeAdminFromLegacyRecords($chat) {
    $chatKey = (string)$chat;
    // Fast-path: skip exclusive lock/write if admin is not present in chat_users.json.
    $map = readJson(baseDir() . '/chat_users.json');
    if (!isset($map[$chatKey])) return;
    $removedHashes = [];
    updateJson(baseDir() . '/chat_users.json', function (array &$mapRef) use ($chatKey, &$removedHashes) {
        if (isset($mapRef[$chatKey])) {
            $removedHashes[] = $mapRef[$chatKey];
            unset($mapRef[$chatKey]);
        }
    });
    foreach (array_unique($removedHashes) as $hash) {
        $file = userFile($hash);
        if (!is_file($file)) continue;
        updateJson($file, function (array &$u) {
            $u = scrubAdminFromStudentArray($u);
        });
    }
}

function saveLoginDetails($chat, $hash, array $from, $newLogin = false) {
    if (isAdmin($from) || isAdminChatId($chat)) return;
    $chatKey = (string)$chat;
    $file = userFile($hash);
    if (!is_file($file)) return;
    $profile = telegramProfile($from);
    $now = indiaNow();
    updateJson($file, function (array &$u) use ($chatKey, $profile, $now, $newLogin) {
        $u = scrubAdminFromStudentArray($u);
        if (!isset($u['linked_chats']) || !is_array($u['linked_chats'])) $u['linked_chats'] = [];
        $entry = $u['linked_chats'][$chatKey] ?? [];
        $entry['telegram_chat_id'] = $chatKey;
        $entry['telegram_username'] = $profile['telegram_username'];
        $entry['telegram_name'] = $profile['telegram_name'];
        if ($newLogin || empty($entry['logged_in_at'])) {
            $entry['logged_in_at'] = $now;
            $entry['login_count'] = (int)($entry['login_count'] ?? 0) + 1;
        }
        $entry['last_activity_at'] = $now;
        $u['linked_chats'][$chatKey] = $entry;

        // Keep top-level fields synced with the most recently active non-admin chat.
        $u['telegram_chat_id'] = $chatKey;
        $u['telegram_username'] = $profile['telegram_username'];
        $u['telegram_name'] = $profile['telegram_name'];
        if ($newLogin || empty($u['logged_in_at'])) {
            $u['logged_in_at'] = $now;
            $u['login_count'] = (int)($u['login_count'] ?? 0) + 1;
        }
        $u['last_activity_at'] = $now;
    });
}
function removeLinkedChat($chat, $hash) {
    $file = userFile($hash);
    if (!is_file($file)) return;
    $chatKey = (string)$chat;
    updateJson($file, function (array &$u) use ($chatKey) {
        if (isset($u['linked_chats'][$chatKey])) unset($u['linked_chats'][$chatKey]);
        $u = scrubAdminFromStudentArray($u);
    });
}
function updateLastActivity($chat, $hash, array $from) {
    if (isAdmin($from) || isAdminChatId($chat)) return;
    $file = userFile($hash);
    if (!is_file($file)) return;
    // Throttle disk writes to once per minute per user so rapid commands avoid flock contention.
    if ((time() - (int)@filemtime($file)) < 60) return;
    saveLoginDetails($chat, $hash, $from, false);
}

function groupedChatUsers(?array $map = null) {
    if ($map === null) $map = readJson(baseDir() . '/chat_users.json');
    $groups = [];
    foreach ($map as $chat => $hash) {
        if (!is_string($hash) || $hash === '' || isAdminChatId($chat)) continue;
        $groups[$hash][] = (string)$chat;
    }
    return $groups;
}
function linkedChatsForHash($hash, ?array $map = null) {
    return groupedChatUsers($map)[$hash] ?? [];
}
function notifyOtherLinkedChats($hash, $joiningChat, array $from, $roll) {
    if (isAdmin($from) || isAdminChatId($joiningChat)) return;
    $profile = telegramProfile($from);
    $who = $profile['telegram_username'] !== '(no username)'
        ? "{$profile['telegram_username']} ({$profile['telegram_name']})"
        : $profile['telegram_name'];
    $notice = "ℹ️ Security notice: A new Telegram account ($who) just logged in to $roll.\n\nUse /logout on any device you want to unlink.";
    foreach (linkedChatsForHash($hash) as $otherChat) {
        if ((string)$otherChat === (string)$joiningChat || isAdminChatId($otherChat)) continue;
        sayTo($otherChat, $notice);
    }
}

// Proactive admin alert when a student's ERP session expires and auto re-login fails (deduplicated until renewed).
function notifyAdminExpired($hash, $roll, $reason = 'Session expired and auto re-login failed.') {
    $meta = readJson(adminMetaFile());
    if (!empty($meta['expired_alerted'][$hash])) return false;

    $u = scrubAdminFromStudentArray(readJson(userFile($hash)));
    $username = $u['telegram_username'] ?? '(not captured)';
    $name = $u['telegram_name'] ?? '(not captured)';
    $istNow = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('d M Y, h:i A');
    $alertText = "SESSION EXPIRED ALERT\n\nRoll No: $roll\nUser: $username ($name)\nTime: $istNow IST\nReason: $reason\n\nAutomatic alerts are paused until renewed.";

    $delivered = false;
    foreach (adminChatIds() as $adminChat) {
        if (sayTo($adminChat, $alertText)) $delivered = true;
    }

    updateJson(adminMetaFile(), function (array &$m) use ($hash, $roll, $username, $name, $reason, $istNow, $delivered) {
        $m['expired_alerted'][$hash] = [
            'at' => time(),
            'alerted_at_ist' => $istNow . ' IST',
            'roll' => $roll,
            'username' => $username,
            'name' => $name,
            'reason' => $reason,
            'delivered' => $delivered,
        ];
    });
    return $delivered;
}
function clearAdminExpiredAlert($hash) {
    $meta = readJson(adminMetaFile());
    if (empty($meta['expired_alerted'][$hash])) return;
    updateJson(adminMetaFile(), function (array &$m) use ($hash) {
        unset($m['expired_alerted'][$hash]);
    });
}

// Live Telegram username/display name lookup via getChat with short TTL caching.
function refreshTelegramProfile($chatId, $force = false, $ttlSeconds = 600) {
    $chatKey = (string)$chatId;
    if ($chatKey === '' || isAdminChatId($chatKey)) return null;
    $meta = readJson(adminMetaFile());
    $cached = $meta['profile_cache'][$chatKey] ?? null;
    if (!$force && is_array($cached) && (time() - (int)($cached['checked_at'] ?? 0)) < $ttlSeconds) {
        return $cached;
    }
    try {
        $res = tg('getChat', ['chat_id' => $chatKey], false, 5);
        if (!empty($res['ok']) && is_array($res['result'])) {
            $r = $res['result'];
            $uname = isset($r['username']) && trim((string)$r['username']) !== ''
                ? '@' . ltrim(trim((string)$r['username']), '@')
                : '(no username)';
            if (isAdminUsername($uname)) return null;
            $fullName = trim(((string)($r['first_name'] ?? '')) . ' ' . ((string)($r['last_name'] ?? '')));
            $profile = [
                'telegram_username' => $uname,
                'telegram_name' => $fullName !== '' ? $fullName : '(not provided)',
                'checked_at' => time(),
            ];
            updateJson(adminMetaFile(), function (array &$m) use ($chatKey, $profile) {
                $m['profile_cache'][$chatKey] = $profile;
            });
            return $profile;
        }
    } catch (Throwable $e) {
        logBotError('getChat profile refresh', $e);
    }
    return is_array($cached) ? $cached : null;
}

function refreshStudentTelegramProfiles($hash, $force = false) {
    $chats = linkedChatsForHash($hash);
    if (!$chats) return;
    $file = userFile($hash);
    if (!is_file($file)) return;
    $updates = [];
    foreach ($chats as $cid) {
        $p = refreshTelegramProfile($cid, $force);
        if ($p !== null) $updates[(string)$cid] = $p;
    }
    if (!$updates) return;
    updateJson($file, function (array &$u) use ($updates) {
        $u = scrubAdminFromStudentArray($u);
        foreach ($updates as $cid => $p) {
            if (!isset($u['linked_chats'][$cid])) {
                $u['linked_chats'][$cid] = ['telegram_chat_id' => $cid];
            }
            $u['linked_chats'][$cid]['telegram_username'] = $p['telegram_username'];
            $u['linked_chats'][$cid]['telegram_name'] = $p['telegram_name'];
            if ((string)($u['telegram_chat_id'] ?? '') === $cid || empty($u['telegram_chat_id'])) {
                $u['telegram_chat_id'] = $cid;
                $u['telegram_username'] = $p['telegram_username'];
                $u['telegram_name'] = $p['telegram_name'];
            }
        }
    });
}

// ---------- admin commands ----------
const ADMIN_PER_PAGE = 10;

function adminToIst($value) {
    if (!$value) return null;
    try {
        $ist = new DateTimeZone('Asia/Kolkata');
        return (new DateTime($value, $ist))->setTimezone($ist);
    } catch (Exception $e) { return null; }
}

function adminUsers($refreshProfiles = false) {
    $users = [];
    $allHashes = [];
    foreach (groupedChatUsers() as $hash => $chats) $allHashes[$hash] = $chats;
    // Include registered student user files even if unlinked only when they have active non-admin chats
    foreach ($allHashes as $hash => $chats) {
        if ($refreshProfiles) refreshStudentTelegramProfiles($hash, true);
        $u = scrubAdminFromStudentArray(readJson(userFile($hash)));
        $dir = studentDir($hash);
        $s = readJson("$dir/status.json");
        $b = readJson("$dir/below75.json");
        $linkedMeta = is_array($u['linked_chats'] ?? null) ? $u['linked_chats'] : [];
        $latestLast = $u['last_activity_at'] ?? null;
        $latestLogin = $u['logged_in_at'] ?? 'Unknown';
        $profiles = [];
        foreach ($chats as $chat) {
            $meta = $linkedMeta[$chat] ?? [];
            if (isAdminUsername($meta['telegram_username'] ?? '')) continue;
            $chatLast = $meta['last_activity_at'] ?? null;
            if ($chatLast && (!$latestLast || strcmp($chatLast, $latestLast) > 0)) $latestLast = $chatLast;
            if (!empty($meta['logged_in_at']) && ($latestLogin === 'Unknown' || strcmp($meta['logged_in_at'], $latestLogin) > 0)) {
                $latestLogin = $meta['logged_in_at'];
            }
            $profiles[] = [
                'chat' => (string)$chat,
                'name' => $meta['telegram_name'] ?? ($u['telegram_name'] ?? '(not captured)'),
                'username' => $meta['telegram_username'] ?? ($u['telegram_username'] ?? '(not captured)'),
                'logged_in_at' => $meta['logged_in_at'] ?? ($u['logged_in_at'] ?? ''),
                'last' => $chatLast ?? ($u['last_activity_at'] ?? 'Unknown'),
                'login_count' => (int)($meta['login_count'] ?? 0),
            ];
        }
        if (!$profiles) continue;
        $expired = is_file("$dir/expired_notice");
        $users[] = [
            'hash' => $hash,
            'chat' => implode(', ', array_column($profiles, 'chat')),
            'chats' => array_column($profiles, 'chat'),
            'profiles' => $profiles,
            'device_count' => count($profiles),
            'roll' => $u['roll'] ?? '(unknown roll)',
            'name' => $profiles[0]['name'] ?? '(not captured)',
            'username' => $profiles[0]['username'] ?? '(not captured)',
            'created' => $u['created_at'] ?? null,
            'login' => $latestLogin,
            'last' => $latestLast,
            'count' => (int)($u['login_count'] ?? 0),
            'expired' => $expired,
            'expired_at' => $expired ? (int)@filemtime("$dir/expired_notice") : null,
            'error' => (string)($s['error'] ?? ''),
            'last_ok' => $s['last_ok'] ?? null,
            'checked_at' => $s['checked_at'] ?? null,
            'below75' => !empty($b['is_below']),
            'attendance_pct' => isset($b['last_percent']) ? (float)$b['last_percent'] : null,
            'attended' => isset($b['attended']) ? (float)$b['attended'] : null,
            'held' => isset($b['held']) ? (float)$b['held'] : null,
            'classes_needed' => isset($b['classes_needed']) ? (int)$b['classes_needed'] : 0,
            'target_percent' => getStudentTarget($dir),
            'below_target' => isset($b['below_target']) ? (bool)$b['below_target'] : !empty($b['is_below']),
            'first_alert_date' => $b['first_alert_date'] ?? null,
            'last_alert_date' => $b['last_alert_date'] ?? null,
            'last_alert_at' => $b['last_alert_at'] ?? null,
            'monitoring_enabled' => isStudentMonitoringEnabled($dir),
        ];
    }
    usort($users, function ($a, $b) { return strnatcasecmp($a['roll'], $b['roll']); });
    return $users;
}

function adminLine(array $u) {
    $devices = $u['device_count'] > 1 ? " ({$u['device_count']} devices)" : '';
    $att = $u['attendance_pct'] !== null ? number_format($u['attendance_pct'], 1) . '%' : 'N/A';
    return $u['roll'] . $devices . ' - ' . $u['username']
        . "\nName: " . $u['name']
        . "\nAttendance: " . $att . ($u['below75'] ? " (need {$u['classes_needed']})" : '')
        . "\nLast activity: " . ($u['last'] ?? 'Unknown')
        . "\nMonitoring: " . (array_key_exists('monitoring_enabled', $u) ? ($u['monitoring_enabled'] ? 'ON' : 'OFF') : 'ON')
        . "\nSession: " . ($u['expired'] ? 'Expired' : 'Active');
}

// ---------- new user access control & admin-online briefing ----------
function accessControlFile() { return baseDir() . '/access_control.json'; }
function accessCooldownSeconds() {
    return defined('ACCESS_RETRY_COOLDOWN_SECONDS') ? max(60, (int)ACCESS_RETRY_COOLDOWN_SECONDS) : ACCESS_RETRY_COOLDOWN_DEFAULT;
}
function adminBriefingIdleSeconds() {
    return defined('ADMIN_BRIEFING_IDLE_SECONDS') ? max(60, (int)ADMIN_BRIEFING_IDLE_SECONDS) : ADMIN_BRIEFING_IDLE_DEFAULT;
}
function sanitizeAccessText($text, $maxLen = 180) {
    $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)$text);
    $clean = trim(preg_replace('/\s+/u', ' ', (string)$clean));
    if (function_exists('mb_substr')) return mb_substr($clean, 0, $maxLen, 'UTF-8');
    return substr($clean, 0, $maxLen);
}
function formatAccessDuration($seconds) {
    $seconds = max(0, (int)$seconds);
    if ($seconds < 60) return 'less than 1 min';
    if ($seconds < 3600) {
        $m = (int)ceil($seconds / 60);
        return $m . ' min';
    }
    $hours = intdiv($seconds, 3600);
    $mins = intdiv($seconds % 3600, 60);
    if ($hours < 24) {
        return $mins > 0 ? "{$hours}h {$mins}m" : ($hours . ($hours === 1 ? ' hour' : ' hours'));
    }
    $days = intdiv($hours, 24);
    $remHours = $hours % 24;
    return $remHours > 0 ? "{$days}d {$remHours}h" : ($days . ($days === 1 ? ' day' : ' days'));
}
function formatIstTimestamp($ts) {
    try {
        $dt = new DateTime('@' . (int)$ts);
        $dt->setTimezone(new DateTimeZone('Asia/Kolkata'));
        return $dt->format('d M Y, h:i A') . ' IST';
    } catch (Exception $e) {
        return date('d M Y, h:i A', (int)$ts);
    }
}
function accessPairKey($chat, $roll) {
    return (string)$chat . '|' . normalizeRoll($roll);
}
function pruneResolvedAccessRequests(array &$requests) {
    $pending = [];
    $resolved = [];
    foreach ($requests as $id => $req) {
        if (!is_array($req)) continue;
        if (($req['status'] ?? '') === 'pending') $pending[$id] = $req;
        else $resolved[$id] = $req;
    }
    if (count($resolved) > ACCESS_RESOLVED_MAX) {
        uasort($resolved, function ($a, $b) {
            return strcmp((string)($b['resolved_at'] ?? ''), (string)($a['resolved_at'] ?? ''));
        });
        $resolved = array_slice($resolved, 0, ACCESS_RESOLVED_MAX, true);
    }
    $requests = $pending + $resolved;
}

// One-time frozen snapshot of all existing chats and previously registered rolls.
// Runs idempotently under a file lock so past users never hit the approval gate even after /logout or /delete.
function ensureAccessBaseline() {
    $file = accessControlFile();
    $current = readJson($file);
    if (!empty($current['baseline_initialized'])) {
        if (!isset($current['baseline_chats']) || !is_array($current['baseline_chats'])) $current['baseline_chats'] = [];
        if (!isset($current['baseline_rolls']) || !is_array($current['baseline_rolls'])) $current['baseline_rolls'] = [];
        if (!isset($current['requests']) || !is_array($current['requests'])) $current['requests'] = [];
        if (!isset($current['approved_access']) || !is_array($current['approved_access'])) $current['approved_access'] = [];
        if (!isset($current['cooldowns']) || !is_array($current['cooldowns'])) $current['cooldowns'] = [];
        if (!isset($current['next_request_num']) || (int)$current['next_request_num'] < 1) $current['next_request_num'] = 101;
        return $current;
    }

    return updateJson($file, function (array &$ac) {
        if (!empty($ac['baseline_initialized'])) return;
        $chats = [];
        $rolls = [];

        $map = readJson(baseDir() . '/chat_users.json');
        foreach ($map as $chatId => $hash) {
            $cid = trim((string)$chatId);
            if ($cid !== '' && !isAdminChatId($cid)) $chats[$cid] = true;
        }

        foreach (glob(baseDir() . '/users/*.json') ?: [] as $uFile) {
            $u = readJson($uFile);
            $normRoll = normalizeRoll($u['roll'] ?? '');
            if ($normRoll !== '') $rolls[$normRoll] = true;
            if (!empty($u['telegram_chat_id'])) {
                $cid = trim((string)$u['telegram_chat_id']);
                if ($cid !== '' && !isAdminChatId($cid) && !isAdminUsername($u['telegram_username'] ?? '')) {
                    $chats[$cid] = true;
                }
            }
            if (is_array($u['linked_chats'] ?? null)) {
                foreach ($u['linked_chats'] as $cid => $meta) {
                    $cidStr = trim((string)$cid);
                    if ($cidStr !== '' && !isAdminChatId($cidStr) && !isAdminUsername($meta['telegram_username'] ?? '')) {
                        $chats[$cidStr] = true;
                    }
                }
            }
        }

        $ac['baseline_initialized'] = true;
        $ac['baseline_at'] = indiaNow();
        $ac['baseline_chats'] = $chats;
        $ac['baseline_rolls'] = $rolls;
        if (!isset($ac['next_request_num']) || (int)$ac['next_request_num'] < 1) $ac['next_request_num'] = 101;
        if (!isset($ac['requests']) || !is_array($ac['requests'])) $ac['requests'] = [];
        if (!isset($ac['approved_access']) || !is_array($ac['approved_access'])) $ac['approved_access'] = [];
        if (!isset($ac['cooldowns']) || !is_array($ac['cooldowns'])) $ac['cooldowns'] = [];
    });
}

function isGrandfatheredAccess($chat, $roll = '') {
    $ac = ensureAccessBaseline();
    $chatKey = (string)$chat;
    if ($chatKey !== '' && !empty($ac['baseline_chats'][$chatKey])) return true;
    $normRoll = normalizeRoll($roll);
    if ($normRoll !== '' && !empty($ac['baseline_rolls'][$normRoll])) return true;
    return false;
}

function hasApprovedAccess($chat, $roll) {
    $ac = ensureAccessBaseline();
    $key = accessPairKey($chat, $roll);
    return !empty($ac['approved_access'][$key]);
}

function markApprovedAccessActivated($chat, $roll) {
    $key = accessPairKey($chat, $roll);
    updateJson(accessControlFile(), function (array &$ac) use ($key) {
        if (!isset($ac['approved_access'][$key]) || !is_array($ac['approved_access'][$key])) return;
        $ac['approved_access'][$key]['activated_at'] = indiaNow();
    });
}

function getPendingRequests(?array $ac = null) {
    if ($ac === null) $ac = ensureAccessBaseline();
    $list = [];
    foreach ($ac['requests'] ?? [] as $req) {
        if (is_array($req) && ($req['status'] ?? '') === 'pending') $list[] = $req;
    }
    usort($list, function ($a, $b) {
        return ((int)($a['requested_ts'] ?? 0)) <=> ((int)($b['requested_ts'] ?? 0));
    });
    return $list;
}

function getPendingRequestForChat($chat, ?array $ac = null) {
    $chatKey = (string)$chat;
    foreach (getPendingRequests($ac) as $req) {
        if ((string)($req['chat_id'] ?? '') === $chatKey) return $req;
    }
    return null;
}

function getActiveCooldown($chat, ?array $ac = null) {
    if ($ac === null) $ac = ensureAccessBaseline();
    $chatKey = (string)$chat;
    $cd = $ac['cooldowns'][$chatKey] ?? null;
    if (!is_array($cd)) return null;
    if ((int)($cd['until'] ?? 0) <= time()) return null;
    return $cd;
}

function accessPendingUserMessage(array $req) {
    return "⏳ Access Request Pending Approval\n\n"
        . "Request ID: {$req['id']}\n"
        . "Roll No: {$req['roll']}\n\n"
        . "Your request has been sent to the admin (@ChanduAkoju01). "
        . "As soon as it is approved, you will automatically receive a welcome message and your account will be activated.";
}

function accessCooldownUserMessage(array $cd) {
    $remaining = max(60, (int)($cd['until'] ?? 0) - time());
    $msg = "⛔ Access Request Not Approved\n\n"
        . "Your previous request for roll {$cd['roll']} was declined.";
    if (!empty($cd['reason'])) $msg .= "\nReason: {$cd['reason']}";
    $msg .= "\n\nPlease wait " . formatAccessDuration($remaining)
        . " before submitting another request (retry after " . formatIstTimestamp($cd['until']) . ")."
        . "\nFor help, contact @ChanduAkoju01.";
    return $msg;
}

function createAccessRequest($chat, $roll, $rawRoll, array $from) {
    ensureAccessBaseline();
    $chatKey = (string)$chat;
    $normRoll = normalizeRoll($roll);
    $profile = telegramProfile($from);
    $safeName = sanitizeAccessText($profile['telegram_name'], 100);
    $safeUsername = sanitizeAccessText($profile['telegram_username'], 64);
    $safeRawRoll = sanitizeAccessText($rawRoll, 40);
    $result = null;

    updateJson(accessControlFile(), function (array &$ac) use ($chatKey, $normRoll, $safeRawRoll, $safeName, $safeUsername, &$result) {
        if (!isset($ac['requests']) || !is_array($ac['requests'])) $ac['requests'] = [];
        if (!isset($ac['cooldowns']) || !is_array($ac['cooldowns'])) $ac['cooldowns'] = [];

        $cd = $ac['cooldowns'][$chatKey] ?? null;
        if (is_array($cd) && (int)($cd['until'] ?? 0) > time()) {
            $result = ['status' => 'cooldown', 'cooldown' => $cd];
            return;
        }
        unset($ac['cooldowns'][$chatKey]);

        foreach ($ac['requests'] as $existing) {
            if (is_array($existing) && ($existing['status'] ?? '') === 'pending' && (string)($existing['chat_id'] ?? '') === $chatKey) {
                $result = ['status' => 'already_pending', 'request' => $existing];
                return;
            }
        }

        $num = max(1, (int)($ac['next_request_num'] ?? 101));
        $id = 'R' . $num;
        while (isset($ac['requests'][$id])) {
            $num++;
            $id = 'R' . $num;
        }
        $ac['next_request_num'] = $num + 1;

        $req = [
            'id' => $id,
            'chat_id' => $chatKey,
            'roll' => $normRoll,
            'raw_roll' => $safeRawRoll !== '' ? $safeRawRoll : $normRoll,
            'telegram_username' => $safeUsername !== '' ? $safeUsername : '(no username)',
            'telegram_name' => $safeName !== '' ? $safeName : '(not provided)',
            'status' => 'pending',
            'admin_notified' => false,
            'admin_notified_at' => null,
            'requested_at' => indiaNow(),
            'requested_ts' => time(),
            'resolved_at' => null,
            'retry_after' => null,
            'reason' => '',
        ];
        $ac['requests'][$id] = $req;
        $result = ['status' => 'created', 'request' => $req];
    });

    return $result;
}

function notifyAdminAccessRequest(array $req) {
    $cooldownLabel = formatAccessDuration(accessCooldownSeconds());
    $alert = "🔔 NEW ACCESS REQUEST ({$req['id']})\n\n"
        . "Roll No: {$req['roll']}\n"
        . "Name: {$req['telegram_name']}\n"
        . "Username: {$req['telegram_username']}\n"
        . "Chat ID: {$req['chat_id']}\n"
        . "Requested: " . formatIstTimestamp($req['requested_ts'] ?? time()) . "\n\n"
        . "Approve & auto-welcome:\n/admin approve {$req['id']}\n\n"
        . "Reject ($cooldownLabel cooldown):\n/admin reject {$req['id']}";

    $delivered = false;
    foreach (adminChatIds() as $adminChat) {
        if (sayTo($adminChat, $alert)) $delivered = true;
    }

    if ($delivered) {
        $reqId = $req['id'];
        updateJson(accessControlFile(), function (array &$ac) use ($reqId) {
            if (isset($ac['requests'][$reqId]) && is_array($ac['requests'][$reqId])) {
                $ac['requests'][$reqId]['admin_notified'] = true;
                $ac['requests'][$reqId]['admin_notified_at'] = indiaNow();
            }
        });
    }
    return $delivered;
}

function markRequestsAdminNotified(array $ids) {
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
    if (!$ids) return;
    updateJson(accessControlFile(), function (array &$ac) use ($ids) {
        $now = indiaNow();
        foreach ($ids as $id) {
            if (isset($ac['requests'][$id]) && is_array($ac['requests'][$id]) && empty($ac['requests'][$id]['admin_notified'])) {
                $ac['requests'][$id]['admin_notified'] = true;
                $ac['requests'][$id]['admin_notified_at'] = $now;
            }
        }
    });
}

function findAccessRequestForAdmin($selector, array $ac, $includeRejected = false) {
    $raw = stripCmdBrackets($selector);
    if ($raw === '') return ['error' => 'missing'];
    $upper = strtoupper($raw);
    $normRoll = normalizeRoll($raw);
    $requests = is_array($ac['requests'] ?? null) ? $ac['requests'] : [];

    // 1. Exact request ID match (e.g. R101 or 101)
    if (isset($requests[$upper]) && is_array($requests[$upper])) {
        $r = $requests[$upper];
        if (($r['status'] ?? '') === 'pending' || ($includeRejected && ($r['status'] ?? '') === 'rejected')) {
            return ['request' => $r];
        }
        return ['error' => 'already_resolved', 'request' => $r];
    }
    if (ctype_digit($raw) && isset($requests['R' . $raw]) && is_array($requests['R' . $raw])) {
        $r = $requests['R' . $raw];
        if (($r['status'] ?? '') === 'pending' || ($includeRejected && ($r['status'] ?? '') === 'rejected')) {
            return ['request' => $r];
        }
        return ['error' => 'already_resolved', 'request' => $r];
    }

    // 2. Match pending requests by Chat ID or normalized Roll
    $pendingByChat = [];
    $pendingByRoll = [];
    foreach ($requests as $r) {
        if (!is_array($r) || ($r['status'] ?? '') !== 'pending') continue;
        if ((string)($r['chat_id'] ?? '') === $raw) $pendingByChat[] = $r;
        if ($normRoll !== '' && normalizeRoll($r['roll'] ?? '') === $normRoll) $pendingByRoll[] = $r;
    }
    if (count($pendingByChat) === 1) return ['request' => $pendingByChat[0]];
    if (count($pendingByChat) > 1) return ['error' => 'ambiguous', 'matches' => $pendingByChat];
    if (count($pendingByRoll) === 1) return ['request' => $pendingByRoll[0]];
    if (count($pendingByRoll) > 1) return ['error' => 'ambiguous', 'matches' => $pendingByRoll];

    // 3. Optional fallback: most recent rejected request (lets admin override cooldown)
    if ($includeRejected) {
        $rejectedMatches = [];
        foreach ($requests as $r) {
            if (!is_array($r) || ($r['status'] ?? '') !== 'rejected') continue;
            if ((string)($r['chat_id'] ?? '') === $raw || ($normRoll !== '' && normalizeRoll($r['roll'] ?? '') === $normRoll)) {
                $rejectedMatches[] = $r;
            }
        }
        if ($rejectedMatches) {
            usort($rejectedMatches, function ($a, $b) {
                return strcmp((string)($b['resolved_at'] ?? ''), (string)($a['resolved_at'] ?? ''));
            });
            $latest = $rejectedMatches[0];
            $sameChat = true;
            foreach ($rejectedMatches as $m) {
                if ((string)($m['chat_id'] ?? '') !== (string)($latest['chat_id'] ?? '')) { $sameChat = false; break; }
            }
            if (!$sameChat) return ['error' => 'ambiguous', 'matches' => $rejectedMatches];
            return ['request' => $latest];
        }
    }

    return ['error' => 'not_found'];
}

function activateApprovedStudent(array $req) {
    global $CURRENT_CHAT, $CURRENT_CHATS, $CURRENT_COOKIE, $CURRENT_USER_DIR;
    $savedCtx = [$CURRENT_CHAT, $CURRENT_CHATS, $CURRENT_COOKIE, $CURRENT_USER_DIR];
    $userChat = (string)$req['chat_id'];
    $roll = normalizeRoll($req['roll']);
    $rawRoll = (string)($req['raw_roll'] ?? $roll);
    $password = $rawRoll;
    $existingHash = resolveExistingAccount($userChat, $roll);
    $hash = $existingHash ?? accountHash($roll);
    $previouslyLinked = linkedChatsForHash($hash);
    $wasAlreadyLinked = in_array($userChat, $previouslyLinked, true);
    $loginSucceeded = false;
    $loginDiag = null;

    $uname = (string)($req['telegram_username'] ?? '');
    $cleanUname = ($uname !== '' && $uname !== '(no username)') ? ltrim($uname, '@') : null;
    $fullName = (string)($req['telegram_name'] ?? '');
    $fakeFrom = ['first_name' => ($fullName !== '(not provided)' ? $fullName : '')];
    if ($cleanUname !== null) $fakeFrom['username'] = $cleanUname;

    try {
        $CURRENT_CHAT = $userChat;
        $CURRENT_CHATS = null;
        $CURRENT_USER_DIR = ensureStudentDir($hash);
        $usedRoll = null;
        $usedPassword = null;
        $usedExtra = null;
        $existingRec = readJson(userFile($hash));
        $savedExtra = is_array($existingRec['login_extra'] ?? null) ? $existingRec['login_extra'] : [];
        $cookie = erpLogin($roll, $password, $rawRoll, $usedRoll, $usedPassword, $savedExtra, $usedExtra, $loginDiag);
        $loginSucceeded = true;
        $CURRENT_COOKIE = $cookie;
        foreach (botPages() as $url) if ($url) getTables($url, true);

        $hadExpired = is_file($CURRENT_USER_DIR . '/expired_notice');
        $cookieEnc = encryptCookie($cookie);
        $passwordEnc = encryptCookie($usedPassword !== null ? $usedPassword : $password);
        $loginRoll = $usedRoll !== null ? $usedRoll : $roll;
        $createdAt = date('c');
        updateJson(userFile($hash), function (array &$record) use ($roll, $loginRoll, $usedExtra, $cookieEnc, $passwordEnc, $createdAt) {
            $record['roll'] = $roll;
            $record['login_roll'] = $loginRoll;
            if (is_array($usedExtra)) $record['login_extra'] = $usedExtra;
            $record['cookie_enc'] = $cookieEnc;
            $record['password_enc'] = $passwordEnc;
            if (empty($record['created_at'])) $record['created_at'] = $createdAt;
        });

        @unlink($CURRENT_USER_DIR . '/expired_notice');
        @unlink($CURRENT_USER_DIR . '/status.json');
        clearAdminExpiredAlert($hash);
        clearState($userChat);
        setCurrentUser($userChat, $hash);
        saveLoginDetails($userChat, $hash, $fakeFrom, true);
        markApprovedAccessActivated($userChat, $roll);

        if (!$wasAlreadyLinked && $previouslyLinked) {
            notifyOtherLinkedChats($hash, $userChat, $fakeFrom, $roll);
        }

        $rollMsg = "✅ <b>Access Approved!</b>\n\n"
            . "Your request (" . escHtml($req['id']) . ") has been approved by the admin and your account is now active.\n\n"
            . "🎓 <b>Roll No:</b> <code>" . escHtml($roll) . "</code>\n"
            . "Your roll number is saved securely and your session renews automatically whenever it expires.";
        $notified = sayTo($userChat, $rollMsg, 'HTML');
        sayTo($userChat, welcomeText($roll, true), 'HTML');

        if ($hadExpired) {
            foreach (linkedChatsForHash($hash) as $otherChat) {
                if ((string)$otherChat === $userChat) continue;
                sayTo($otherChat, "✅ The ERP session for $roll was refreshed. Automatic alerts have resumed.");
            }
        }
        return ['ok' => true, 'roll' => $roll, 'hash' => $hash, 'notified' => $notified];
    } catch (Throwable $e) {
        logBotError('approved activation', $e);
        setState($userChat, ['step' => 'roll']);
        $errMsg = $e->getMessage();
        if ($loginSucceeded) {
            $reasonText = 'Your ERP login worked, but I could not load your report pages right now.';
        } elseif (strpos($errMsg, 'ERP login failed: password change required') === 0) {
            $reasonText = 'The ERP requires you to change your default password on the website first.';
        } elseif (strpos($errMsg, 'ERP login failed: captcha') === 0) {
            $reasonText = 'The ERP login page currently requires a CAPTCHA.';
        } elseif (strpos($errMsg, 'ERP login failed: batch') === 0) {
            $reasonText = 'The ERP rejected the batch year selection.';
        } elseif (strpos($errMsg, 'ERP login failed: no HTML login form') === 0) {
            $reasonText = 'The ERP login page is not returning a standard login form right now.';
        } elseif (strpos($errMsg, 'ERP login failed') === 0) {
            $reasonText = "The ERP rejected roll number " . escHtml($roll) . ". <b>Please double-check your exact roll number and send it again</b> (no re-approval needed for your approved roll).";
        } else {
            $reasonText = 'I could not reach the ERP right now. <b>Please send your roll number again in a moment.</b>';
        }
        $userNotice = "✅ Access Approved (" . escHtml($req['id']) . ")!\n\n"
            . "You have been approved by the admin, so you do not need to request access again.\n"
            . "However, automatic ERP sign-in did not complete yet:\n$reasonText\n\n"
            . rollPromptText();
        $notified = sayTo($userChat, $userNotice, 'HTML');
        return [
            'ok' => false,
            'roll' => $roll,
            'error' => $errMsg,
            'diag' => $loginDiag,
            'notified' => $notified,
            'login_succeeded' => $loginSucceeded,
        ];
    } finally {
        [$CURRENT_CHAT, $CURRENT_CHATS, $CURRENT_COOKIE, $CURRENT_USER_DIR] = $savedCtx;
    }
}

function adminRequestsCommand($chat, $arg = '') {
    $ac = ensureAccessBaseline();
    $pending = getPendingRequests($ac);
    if (!$pending) {
        say("No pending access requests.\n\nUse /admin approve <id|roll|chat_id> to approve any newly submitted or rejected request.");
        return;
    }
    $pages = (int)ceil(count($pending) / ADMIN_PER_PAGE);
    $page = min($pages, max(1, (int)$arg));
    $slice = array_slice($pending, ($page - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
    $lines = [];
    $newlyMarked = [];
    foreach ($slice as $r) {
        $unnotifiedTag = empty($r['admin_notified']) ? ' [UNNOTIFIED]' : '';
        if (empty($r['admin_notified'])) $newlyMarked[] = $r['id'];
        $lines[] = "{$r['id']}$unnotifiedTag | {$r['roll']} | {$r['telegram_username']}\n"
            . "Name: {$r['telegram_name']} | Chat: {$r['chat_id']}\n"
            . "Requested: " . formatIstTimestamp($r['requested_ts'] ?? time()) . "\n"
            . "Approve: /admin approve {$r['id']}\n"
            . "Reject: /admin reject {$r['id']}";
    }
    $text = "PENDING ACCESS REQUESTS - page $page of $pages (total " . count($pending) . ")\n\n"
        . implode("\n\n", $lines);
    if ($page < $pages) $text .= "\n\nNext: /admin requests " . ($page + 1);
    say($text);
    if ($newlyMarked) markRequestsAdminNotified($newlyMarked);
}

function adminApproveCommand($chat, $rawArg) {
    $selector = trim((string)$rawArg);
    if ($selector === '') {
        say("Use: /admin approve <id|roll|chat_id>\nExample: /admin approve R101\nView queue: /admin requests");
        return;
    }
    $ac = ensureAccessBaseline();
    $found = findAccessRequestForAdmin($selector, $ac, true);
    if (!empty($found['error'])) {
        if ($found['error'] === 'ambiguous') {
            $opts = [];
            foreach ($found['matches'] as $m) {
                $opts[] = "- {$m['id']} | {$m['roll']} | {$m['telegram_username']} (Chat: {$m['chat_id']})";
            }
            say("Multiple requests matched '$selector'. Please specify the exact Request ID or Chat ID:\n\n" . implode("\n", $opts));
            return;
        }
        if ($found['error'] === 'already_resolved') {
            $r = $found['request'];
            say("Request {$r['id']} ({$r['roll']}) is already {$r['status']}.");
            return;
        }
        say("No pending or rejected access request found for '$selector'.\nUse /admin requests to view the queue.");
        return;
    }

    $req = $found['request'];
    $reqId = $req['id'];
    $userChat = (string)$req['chat_id'];
    $normRoll = normalizeRoll($req['roll']);
    $pairKey = accessPairKey($userChat, $normRoll);

    updateJson(accessControlFile(), function (array &$state) use ($reqId, $userChat, $normRoll, $pairKey) {
        if (isset($state['requests'][$reqId]) && is_array($state['requests'][$reqId])) {
            $state['requests'][$reqId]['status'] = 'approved';
            $state['requests'][$reqId]['resolved_at'] = indiaNow();
            $state['requests'][$reqId]['retry_after'] = null;
            $state['requests'][$reqId]['admin_notified'] = true;
        }
        unset($state['cooldowns'][$userChat]);
        $state['approved_access'][$pairKey] = [
            'approved_at' => indiaNow(),
            'activated_at' => null,
            'roll' => $normRoll,
            'chat_id' => $userChat,
            'request_id' => $reqId,
        ];
        if (isset($state['requests']) && is_array($state['requests'])) {
            pruneResolvedAccessRequests($state['requests']);
        }
    });

    $res = activateApprovedStudent($req);
    $notifyLine = $res['notified'] ? 'Delivered' : 'Failed (user may have blocked the bot)';
    if (!empty($res['ok'])) {
        say("✅ APPROVED & ACTIVATED\n\n"
            . "Request ID: $reqId\n"
            . "Roll No: $normRoll\n"
            . "User: {$req['telegram_username']} ({$req['telegram_name']})\n"
            . "ERP Sign-in: Success\n"
            . "Welcome message: $notifyLine");
    } else {
        $reply = "⚠️ APPROVED (ERP Sign-in Pending)\n\n"
            . "Request ID: $reqId\n"
            . "Roll No: $normRoll\n"
            . "User: {$req['telegram_username']} ({$req['telegram_name']})\n"
            . "ERP Sign-in: Failed ({$res['error']})\n"
            . "User notice: $notifyLine\n\n"
            . "The user can resend their exact roll number to complete login without requesting approval again.";
        if (is_array($res['diag'] ?? null)) {
            $d = $res['diag'];
            $reply .= "\n\n[Admin debug]\nURL: {$d['url']}\nForm: {$d['form']}\nERP reply: {$d['err']}";
        }
        say($reply);
    }
}

function adminRejectCommand($chat, $rawArg) {
    $rawArg = trim((string)$rawArg);
    if ($rawArg === '') {
        say("Use: /admin reject <id|roll|chat_id> [optional reason]\nExample: /admin reject R101 Invalid roll number");
        return;
    }
    $parts = preg_split('/\s+/', $rawArg, 2);
    $selector = $parts[0] ?? '';
    $reason = isset($parts[1]) ? sanitizeAccessText($parts[1], 180) : '';

    $ac = ensureAccessBaseline();
    $found = findAccessRequestForAdmin($selector, $ac, false);
    if (!empty($found['error'])) {
        if ($found['error'] === 'ambiguous') {
            $opts = [];
            foreach ($found['matches'] as $m) {
                $opts[] = "- {$m['id']} | {$m['roll']} | {$m['telegram_username']} (Chat: {$m['chat_id']})";
            }
            say("Multiple pending requests matched '$selector'. Please specify the exact Request ID or Chat ID:\n\n" . implode("\n", $opts));
            return;
        }
        if ($found['error'] === 'already_resolved') {
            $r = $found['request'];
            say("Request {$r['id']} ({$r['roll']}) is already {$r['status']}.");
            return;
        }
        say("No pending access request found for '$selector'.\nUse /admin requests to view the queue.");
        return;
    }

    $req = $found['request'];
    $reqId = $req['id'];
    $userChat = (string)$req['chat_id'];
    $normRoll = normalizeRoll($req['roll']);
    $cooldownSec = accessCooldownSeconds();
    $until = time() + $cooldownSec;

    updateJson(accessControlFile(), function (array &$state) use ($reqId, $userChat, $normRoll, $until, $reason) {
        if (isset($state['requests'][$reqId]) && is_array($state['requests'][$reqId])) {
            $state['requests'][$reqId]['status'] = 'rejected';
            $state['requests'][$reqId]['resolved_at'] = indiaNow();
            $state['requests'][$reqId]['retry_after'] = $until;
            $state['requests'][$reqId]['reason'] = $reason;
            $state['requests'][$reqId]['admin_notified'] = true;
        }
        $state['cooldowns'][$userChat] = [
            'until' => $until,
            'reason' => $reason,
            'roll' => $normRoll,
            'rejected_at' => indiaNow(),
            'request_id' => $reqId,
        ];
        if (isset($state['requests']) && is_array($state['requests'])) {
            pruneResolvedAccessRequests($state['requests']);
        }
    });
    clearState($userChat);

    $userMsg = "⛔ Access Request Declined\n\n"
        . "Your request ($reqId) for roll $normRoll was not approved by the admin.";
    if ($reason !== '') $userMsg .= "\nReason: $reason";
    $userMsg .= "\n\nYou may try again after " . formatAccessDuration($cooldownSec)
        . " (" . formatIstTimestamp($until) . ").\nFor queries, contact @ChanduAkoju01.";
    $notified = sayTo($userChat, $userMsg);

    $notifyLine = $notified ? 'Delivered' : 'Failed (user may have blocked the bot)';
    say("⛔ REQUEST REJECTED\n\n"
        . "Request ID: $reqId\n"
        . "Roll No: $normRoll\n"
        . "User: {$req['telegram_username']} ({$req['telegram_name']})\n"
        . "Cooldown: " . formatAccessDuration($cooldownSec) . " (until " . formatIstTimestamp($until) . ")\n"
        . ($reason !== '' ? "Reason: $reason\n" : '')
        . "User notification: $notifyLine");
}

function maybeSendAdminOnlineBriefing($chat, $lower) {
    if ((int)$chat <= 0) return;
    $chatKey = (string)$chat;
    $nowTs = time();
    $idleThreshold = adminBriefingIdleSeconds();
    $isDirectAdminDashboard = (bool)preg_match('/^\/?admin$/', $lower);
    $shouldBrief = false;

    updateJson(adminMetaFile(), function (array &$meta) use ($chatKey, $nowTs, $idleThreshold, $isDirectAdminDashboard, &$shouldBrief) {
        if (!isset($meta['presence']) || !is_array($meta['presence'])) $meta['presence'] = [];
        $entry = is_array($meta['presence'][$chatKey] ?? null) ? $meta['presence'][$chatKey] : [];
        $lastSeen = (int)($entry['last_seen_at'] ?? 0);
        $isReturning = ($lastSeen === 0) || (($nowTs - $lastSeen) >= $idleThreshold);

        $entry['last_seen_at'] = $nowTs;
        if ($isDirectAdminDashboard) {
            $entry['last_briefing_at'] = $nowTs;
        } elseif ($isReturning) {
            $shouldBrief = true;
            $entry['last_briefing_at'] = $nowTs;
        }
        $meta['presence'][$chatKey] = $entry;
    });

    if (!$shouldBrief) return;
    if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) return;

    try {
        adminSummary(adminUsers(false), 'Admin Online Briefing', true);
    } catch (Throwable $e) {
        logBotError('admin online briefing', $e);
    }
}

function stripOuterMsgBrackets($text) {
    $s = trim((string)$text);
    if (strlen($s) >= 2) {
        $first = $s[0];
        $last = $s[strlen($s) - 1];
        if (
            ($first === '<' && $last === '>') ||
            ($first === '[' && $last === ']') ||
            ($first === '"' && $last === '"')
        ) {
            $s = trim(substr($s, 1, -1));
        }
    }
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
    if (function_exists('mb_substr')) {
        if (mb_strlen($s, 'UTF-8') > 3500) $s = mb_substr($s, 0, 3500, 'UTF-8');
    } elseif (strlen($s) > 3500) {
        $s = substr($s, 0, 3500);
    }
    return trim($s);
}

function findRegisteredAccountByRoll($roll) {
    $norm = normalizeRoll(stripCmdBrackets($roll));
    if ($norm === '') return null;
    $map = readJson(baseDir() . '/chat_users.json');
    $groups = groupedChatUsers($map);
    $canon = accountHash($norm);
    $hash = null;
    $userData = [];

    if (is_file(userFile($canon)) || !empty($groups[$canon])) {
        $hash = $canon;
        $raw = is_file(userFile($canon)) ? readJson(userFile($canon)) : [];
        $userData = is_array($raw) ? scrubAdminFromStudentArray($raw) : [];
    } else {
        $usersDir = baseDir() . '/users';
        if (is_dir($usersDir)) {
            foreach (glob($usersDir . '/*.json') ?: [] as $file) {
                $raw = readJson($file);
                if (!is_array($raw)) continue;
                $fileRoll = normalizeRoll($raw['roll'] ?? '');
                if ($fileRoll === $norm) {
                    $hash = basename($file, '.json');
                    $userData = scrubAdminFromStudentArray($raw);
                    break;
                }
            }
        }
    }

    if ($hash === null || $hash === '') return null;
    $displayRoll = normalizeRoll($userData['roll'] ?? '') ?: $norm;
    return [
        'hash' => $hash,
        'roll' => $displayRoll,
        'user' => $userData,
        'chats' => $groups[$hash] ?? [],
    ];
}

function adminDeleteAccountByRoll($roll) {
    $norm = normalizeRoll(stripCmdBrackets($roll));
    if ($norm === '') {
        return ['ok' => false, 'status' => 400, 'error' => 'Please provide a roll number. Example: /delete 253337P'];
    }
    $acct = findRegisteredAccountByRoll($norm);
    if (!$acct) {
        return ['ok' => false, 'status' => 404, 'error' => "No registered account found for $norm."];
    }

    $hash = $acct['hash'];
    $displayRoll = $acct['roll'];
    $user = $acct['user'];
    $unlinkedChats = [];

    updateJson(baseDir() . '/chat_users.json', function (array &$map) use ($hash, &$unlinkedChats) {
        foreach ($map as $cid => $mappedHash) {
            if ($mappedHash === $hash) {
                $unlinkedChats[] = (string)$cid;
                unset($map[$cid]);
            }
        }
    });

    // Clear any stealth admin view pointing at the deleted account.
    updateJson(adminViewFile(), function (array &$views) use ($hash) {
        foreach ($views as $admChat => $viewHash) {
            if ($viewHash === $hash) unset($views[$admChat]);
        }
    });

    // Clear any pending login/input state for the unlinked chats.
    if ($unlinkedChats) {
        updateJson(baseDir() . '/states.json', function (array &$states) use ($unlinkedChats) {
            foreach ($unlinkedChats as $cid) {
                unset($states[$cid]);
            }
        });
    }

    $userPath = userFile($hash);
    if (is_file($userPath)) @unlink($userPath);
    if (is_file($userPath . '.lock')) @unlink($userPath . '.lock');
    removeDirFiles(studentDir($hash));
    clearAdminExpiredAlert($hash);

    return [
        'ok' => true,
        'status' => 200,
        'roll' => $displayRoll,
        'username' => (string)($user['telegram_username'] ?? '(no username)'),
        'name' => (string)($user['telegram_name'] ?? 'Unknown'),
        'unlinked_chats' => count($unlinkedChats),
    ];
}

function formatAdminDeleteResult(array $res) {
    if (empty($res['ok'])) {
        return '❌ ' . ($res['error'] ?? 'Could not delete account.');
    }
    $who = trim(($res['username'] ?? '') !== '' && ($res['username'] ?? '') !== '(no username)'
        ? $res['username'] . ' (' . ($res['name'] ?? 'Unknown') . ')'
        : ($res['name'] ?? 'Unknown'));
    return "🗑️ Account deleted: {$res['roll']}\n"
        . "User: $who\n"
        . "Unlinked chats: {$res['unlinked_chats']}\n"
        . "Saved session, data folder, and alerts have been permanently removed.";
}

function adminSendMessageToRoll($roll, $rawMessage) {
    $norm = normalizeRoll(stripCmdBrackets($roll));
    $cleanMsg = stripOuterMsgBrackets($rawMessage);
    if ($norm === '' || $cleanMsg === '') {
        return [
            'ok' => false,
            'status' => 400,
            'error' => 'Use: /send <roll> <message> (example: /send 253337P <today is a holiday>)',
        ];
    }

    $acct = findRegisteredAccountByRoll($norm);
    if (!$acct) {
        return ['ok' => false, 'status' => 404, 'error' => "No registered account found for $norm."];
    }

    $chats = $acct['chats'];
    if (!$chats) {
        return ['ok' => false, 'status' => 404, 'error' => "Account {$acct['roll']} has no active linked Telegram chats."];
    }

    $sent = 0;
    $failed = 0;
    foreach ($chats as $cid) {
        if (sayTo($cid, $cleanMsg)) {
            $sent++;
        } else {
            $failed++;
        }
    }

    $user = $acct['user'];
    return [
        'ok' => $sent > 0,
        'status' => $sent > 0 ? 200 : 502,
        'roll' => $acct['roll'],
        'username' => (string)($user['telegram_username'] ?? '(no username)'),
        'name' => (string)($user['telegram_name'] ?? 'Unknown'),
        'total_chats' => count($chats),
        'sent' => $sent,
        'failed' => $failed,
        'message' => $cleanMsg,
        'error' => $sent > 0 ? null : 'Telegram delivery failed for all linked chats.',
    ];
}

function formatAdminSendMessageResult(array $res) {
    if (empty($res['ok']) && empty($res['total_chats'])) {
        return '❌ ' . ($res['error'] ?? 'Could not send message.');
    }
    $who = trim(($res['username'] ?? '') !== '' && ($res['username'] ?? '') !== '(no username)'
        ? $res['username'] . ' (' . ($res['name'] ?? 'Unknown') . ')'
        : ($res['name'] ?? 'Unknown'));
    $icon = !empty($res['ok']) ? '✅' : '❌';
    $statusText = !empty($res['ok']) ? 'Message sent' : 'Delivery failed';
    return "$icon $statusText to {$res['roll']}\n"
        . "User: $who\n"
        . "Delivered: {$res['sent']}/{$res['total_chats']}"
        . (!empty($res['failed']) ? " (Failed: {$res['failed']})" : '')
        . "\nMessage: {$res['message']}";
}

function isRollTargetToken($token) {
    $norm = normalizeRoll(stripCmdBrackets($token));
    if ($norm === '' || strlen($norm) < 4 || strlen($norm) > 20) return false;
    if (!preg_match('/^[A-Z0-9]+$/', $norm)) return false;
    if (findRegisteredAccountByRoll($norm) !== null) return true;
    // Matches typical roll shapes like 253337P (digits + letter) without catching years like 2026 or words like Today.
    return (bool)(preg_match('/\d/', $norm) && preg_match('/[A-Z]/', $norm));
}

function adminBroadcastMessage($rawMessage) {
    $cleanMsg = stripOuterMsgBrackets($rawMessage);
    if ($cleanMsg === '') {
        return [
            'ok' => false,
            'status' => 400,
            'error' => 'Use: /send <message> (or /send all <message>)',
        ];
    }

    $groups = groupedChatUsers();
    $uniqueChats = [];
    foreach ($groups as $chats) {
        foreach ($chats as $cid) {
            $cid = (string)$cid;
            if ($cid !== '' && !isAdminChatId($cid)) $uniqueChats[$cid] = true;
        }
    }
    $chatIds = array_keys($uniqueChats);
    if (!$chatIds) {
        return [
            'ok' => false,
            'status' => 404,
            'error' => 'No active registered student chats found.',
        ];
    }

    $sent = 0;
    $failed = 0;
    foreach ($chatIds as $cid) {
        if (sayTo($cid, $cleanMsg)) {
            $sent++;
        } else {
            $failed++;
        }
        usleep(35000); // stay safely under Telegram broadcast rate limit
    }

    return [
        'ok' => $sent > 0,
        'status' => $sent > 0 ? 200 : 502,
        'scope' => 'all',
        'total_accounts' => count($groups),
        'total_chats' => count($chatIds),
        'sent' => $sent,
        'failed' => $failed,
        'message' => $cleanMsg,
        'error' => $sent > 0 ? null : 'Telegram delivery failed for all active chats.',
    ];
}

function formatAdminBroadcastResult(array $res) {
    if (empty($res['ok']) && empty($res['total_chats'])) {
        return '❌ ' . ($res['error'] ?? 'Could not send broadcast message.');
    }
    $icon = !empty($res['ok']) ? '📢' : '❌';
    $statusText = !empty($res['ok']) ? 'Broadcast sent to all users' : 'Broadcast delivery failed';
    return "$icon $statusText\n"
        . "Delivered: {$res['sent']}/{$res['total_chats']} chats ({$res['total_accounts']} accounts)"
        . (!empty($res['failed']) ? "\nFailed: {$res['failed']}" : '')
        . "\nMessage: {$res['message']}";
}

function handleAdminSendPayload($rawPayload, $prefix = '/send') {
    $payload = trim((string)$rawPayload);
    if ($payload === '') {
        return "Use:\n"
            . "$prefix <today is a holiday> (broadcast to all users)\n"
            . "$prefix all <today is a holiday> (broadcast to all users)\n"
            . "$prefix 253337P <today is a holiday> (single student)\n"
            . "$prefix result <sem3> (bulk exam results)";
    }
    if (preg_match('/^all\s+(.+)$/is', $payload, $am)) {
        return formatAdminBroadcastResult(adminBroadcastMessage($am[1]));
    }
    if (preg_match('/^(\S+)\s+(.+)$/is', $payload, $dm)) {
        $first = $dm[1];
        $rest = $dm[2];
        $payloadIsOneBracketedMsg = (bool)preg_match('/^<[^<>]+>$/s', $payload)
            || (bool)preg_match('/^\[[^\[\]]+\]$/s', $payload)
            || (bool)preg_match('/^"[^"]+"$/s', $payload);
        $firstIsBracketedRoll = (bool)preg_match('/^<[A-Za-z0-9]+>$/', $first);
        $firstChar = substr($first, 0, 1);
        $looksDirect = !$payloadIsOneBracketedMsg && (
            $firstIsBracketedRoll
                ? isRollTargetToken($first)
                : ($firstChar !== '<' && $firstChar !== '[' && $firstChar !== '"' && isRollTargetToken($first))
        );
        if ($looksDirect) {
            return formatAdminSendMessageResult(adminSendMessageToRoll($first, $rest));
        }
    }
    return formatAdminBroadcastResult(adminBroadcastMessage($payload));
}

function adminHelp() {
    return "ACCESS APPROVALS:\n"
        . "/admin requests\n"
        . "/admin approve <id|roll|chat_id>\n"
        . "/admin reject <id|roll|chat_id> [reason]\n\n"
        . "ACCOUNT MANAGEMENT & MESSAGING:\n"
        . "/delete <roll>\n"
        . "/admin delete <roll>\n"
        . "/send <message> (all users)\n"
        . "/send all <message> (all users)\n"
        . "/send <roll> <message> (one student)\n"
        . "/admin send <message> (all users)\n"
        . "/admin send <roll> <message> (one student)\n\n"
        . "DASHBOARD & MONITORING:\n"
        . "/student [roll]\n"
        . "/admin users 1\n"
        . "/admin user <roll>\n"
        . "/admin view <roll>\n"
        . "/admin exit\n"
        . "/admin below75\n"
        . "/admin expired\n"
        . "/admin rolls\n"
        . "/admin monitor\n"
        . "/admin monitoring [on|off]\n"
        . "/admin monitoring <roll> on|off\n"
        . "/admin dayorder\n"
        . "/admin dayorder set 4\n"
        . "/admin timetable\n\n"
        . "EXAM RESULT BROADCAST (ADMIN ONLY):\n"
        . "/send result <sem3>\n"
        . "/admin send result <sem3>\n\n"
        . "BOT CONTROL (ADMIN ONLY):\n"
        . "/admin status (check running/paused/stopped)\n"
        . "/admin pause [30m|2h|1d] [reason]\n"
        . "/admin stop [reason]\n"
        . "/admin resume\n"
        . "Shortcuts: /pause, /stop, /resume\n\n"
        . "CLASS RESULT ANALYSIS (ADMIN ONLY):\n"
        . "/admin analyze sem3\n"
        . "/admin analyze sem3 cache\n"
        . "/admin analyze sem3 253301P 253366P\n"
        . "/analyze sem3";
}

function adminSummary(array $users, $title = 'Admin dashboard', $includeDetails = false) {
    $ist = new DateTimeZone('Asia/Kolkata');
    $now = new DateTime('now', $ist);
    $today = $now->format('Y-m-d');
    $weekStart = (clone $now)->modify('-6 days')->format('Y-m-d');
    $activeToday = $activeWeek = $activeSessions = $newToday = $expired = $errors = $below75 = $totalChats = 0;
    $expiredRolls = [];

    foreach ($users as $u) {
        $totalChats += (int)$u['device_count'];
        $last = adminToIst($u['last']);
        if ($last) {
            if ($last->format('Y-m-d') === $today) $activeToday++;
            if ($last->format('Y-m-d') >= $weekStart) $activeWeek++;
        }
        $created = adminToIst($u['created']);
        if ($created && $created->format('Y-m-d') === $today) $newToday++;
        if ($u['expired']) {
            $expired++;
            $expiredRolls[] = $u['roll'];
        } elseif ($u['error'] !== '') {
            $errors++;
        } else {
            $activeSessions++;
        }
        if ($u['below75']) $below75++;
    }

    $pending = getPendingRequests();
    $pendingCount = count($pending);
    $stamp = (int)@file_get_contents(baseDir() . '/last_multi_check');
    $checked = $stamp ? (new DateTime("@$stamp"))->setTimezone($ist)->format('d M, h:i A') : 'Never';

    $stats = [
        'Bot status' => formatBotStateSummaryLine(getBotState()),
        'Logged-in accounts' => count($users),
        'Active accounts' => $activeSessions,
        'Expired sessions' => $expired,
        'Error / failed checks' => $errors,
        'Pending approval requests' => $pendingCount,
        'Linked Telegram chats' => $totalChats,
        'Active today' => $activeToday,
        'Active in last 7 days' => $activeWeek,
        'Below 75% attendance' => $below75,
        'Registered or renewed today' => $newToday,
        'Last background check' => $checked,
    ];

    $details = [];
    $newlyMarked = [];
    if ($includeDetails || $expiredRolls || $pending) {
        if ($expiredRolls) {
            $shown = array_slice($expiredRolls, 0, 10);
            $extra = count($expiredRolls) > 10 ? ' (+' . (count($expiredRolls) - 10) . ' more)' : '';
            $details[] = "Expired sessions ($expired): " . implode(', ', $shown) . $extra;
        }
        if ($pending) {
            $pLines = [];
            foreach (array_slice($pending, 0, 10) as $r) {
                $flag = empty($r['admin_notified']) ? ' [NEW]' : '';
                if (empty($r['admin_notified'])) $newlyMarked[] = $r['id'];
                $pLines[] = "- {$r['id']}$flag | {$r['roll']} | {$r['telegram_username']} (/admin approve {$r['id']})";
            }
            if (count($pending) > 10) $pLines[] = '+' . (count($pending) - 10) . ' more (/admin requests)';
            $details[] = "Pending approval requests ($pendingCount):\n" . implode("\n", $pLines);
        }
    }

    if (canDraw()) {
        $rows = [];
        foreach ($stats as $label => $value) $rows[] = [cell($label), cell($value)];
        sendCard($title, 'As of ' . $now->format('d M Y, h:i A') . ' IST', ['Item', 'Value'], $rows);
        $follow = '';
        if ($details) $follow .= implode("\n\n", $details) . "\n\n";
        $follow .= adminHelp();
        say($follow);
    } else {
        $text = strtoupper($title) . "\n";
        foreach ($stats as $label => $value) $text .= "\n$label: $value";
        if ($details) $text .= "\n\n" . implode("\n\n", $details);
        say("$text\n\n" . adminHelp());
    }

    if ($newlyMarked) markRequestsAdminNotified($newlyMarked);
}

function duration($seconds) {
    if ($seconds < 3600) return max(0, intdiv($seconds, 60)) . ' min';
    if ($seconds < 86400) return intdiv($seconds, 3600) . ' hours';
    return intdiv($seconds, 86400) . ' days';
}

function rollList() {
    $groups = groupedChatUsers();
    if (!$groups) { say('No logged-in users.'); return; }

    $lines = [];
    foreach ($groups as $hash => $chats) {
        refreshStudentTelegramProfiles($hash, true);
        $u = scrubAdminFromStudentArray(readJson(userFile($hash)));
        $dir = studentDir($hash);
        $s = readJson("$dir/status.json");
        $b = readJson("$dir/below75.json");
        $start = strtotime($u['created_at'] ?? '') ?: null;
        $roll = $u['roll'] ?? '(unknown roll)';
        $uname = $u['telegram_username'] ?? '(no username)';
        if ($uname === '(no username)' && !empty($u['telegram_name']) && $u['telegram_name'] !== '(not provided)') {
            $uname = $u['telegram_name'];
        }
        $dev = count($chats) > 1 ? ' (' . count($chats) . ' devices)' : '';
        $attTag = isset($b['last_percent']) ? ' | ' . number_format((float)$b['last_percent'], 1) . '%' : '';

        if (is_file("$dir/expired_notice")) {
            $end = filemtime("$dir/expired_notice");
            $line = "$roll$dev | $uname | Expired$attTag" . ($start ? ' | Lasted ' . duration($end - $start) : '');
        } else {
            $status = !empty($s['error']) ? 'Error' : (!empty($s['last_ok']) ? 'Active' : 'Not checked');
            $line = "$roll$dev | $uname | $status$attTag";
            if (!empty($s['checked_at'])) {
                $dt = adminToIst('@' . $s['checked_at']);
                if ($dt) $line .= ' | Checked ' . $dt->format('d M h:i A');
            }
            if ($start) $line .= ' | ' . duration(time() - $start);
        }
        $lines[] = $line;
    }

    natcasesort($lines);
    $total = count($lines);
    foreach (array_chunk(array_values($lines), 30) as $n => $part) {
        $text = "LOGGED IN ROLL NUMBERS ($total)\nUsernames refreshed live from Telegram\n";
        foreach ($part as $i => $line) $text .= "\n" . ($n * 30 + $i + 1) . ". $line";
        say($text);
    }
}

// Short, readable reason for a saved monitoring error
function failReason($error) {
    if (strpos($error, 'Telegram') === 0) return 'Telegram send failed';
    if (preg_match('/^Request failed \(HTTP (\d+)\)/', $error, $m))
        return (int)$m[1] >= 400 ? "ERP error (HTTP {$m[1]})" : 'ERP not responding';
    if (strpos($error, 'No table found') === 0) return 'No table found';
    return 'Other (see server log)';
}

// Failed accounts from their latest check. Expired sessions are only counted, not listed.
function failedAccounts() {
    $list = [];
    foreach (array_keys(groupedChatUsers()) as $hash) {
        $s = readJson(studentDir($hash) . '/status.json');
        $error = $s['error'] ?? '';
        if ($error === '' || strpos($error, 'ERP login expired') === 0) continue;
        $roll = readJson(userFile($hash))['roll'] ?? '(unknown roll)';
        $list[] = "$roll: " . failReason($error);
    }
    natcasesort($list);
    return array_values($list);
}

function monitorStatus() {
    $globalOn = isGlobalMonitoringEnabled();
    $mutedCount = countMutedStudents();
    $m = readJson(baseDir() . '/monitor.json');
    $toggleLine = "\nDashboard monitoring: " . ($globalOn ? 'ON' : 'OFF (paused globally)')
        . "\nStudents opted out: $mutedCount"
        . "\nToggle: /admin monitoring on|off  or  /admin monitoring <roll> on|off";
    if (empty($m['finished'])) {
        say('MONITORING: ' . ($globalOn ? 'Stopped (no completed run recorded yet).' : 'Paused globally by admin.') . $toggleLine);
        return;
    }

    $age = time() - $m['finished'];
    if (!$globalOn) $status = 'Paused globally';
    elseif ($age > 600) $status = 'Stopped';
    elseif ($m['failed'] && !$m['ok']) $status = 'All failing';
    elseif ($m['failed']) $status = 'Degraded';
    else $status = 'Working';

    $finishedDt = adminToIst('@' . $m['finished']);
    $text = "MONITORING: $status"
        . "\nLast run: " . ($finishedDt ? $finishedDt->format('d M h:i A') : 'Unknown') . ' (' . intdiv($age, 60) . ' min ago)'
        . "\nDuration: " . max(0, $m['finished'] - $m['started']) . ' sec'
        . "\nSuccess: {$m['ok']} | Failed: {$m['failed']} | Expired: {$m['expired']}";
    if (!empty($m['skipped_muted'])) $text .= " | Skipped (OFF): {$m['skipped_muted']}";
    if (isset($m['linked_chats'])) $text .= "\nLinked chats notified: {$m['linked_chats']}";
    $text .= $toggleLine;

    $failed = failedAccounts();
    if ($failed) {
        $text .= "\n\nFailed accounts:\n" . implode("\n", array_slice($failed, 0, 20));
        if (count($failed) > 20) $text .= "\n+" . (count($failed) - 20) . ' more';
    }
    say($text);
}

function openStealthAdminView($chat, $roll, $silent = false) {
    $roll = normalizeRoll($roll);
    if ($roll === '') { say('Use: /admin view <roll>'); return false; }
    $hash = resolveExistingAccount($chat, $roll);
    if ($hash === null || !is_file(userFile($hash))) {
        say("No registered student found for roll $roll.");
        return false;
    }
    setAdminView($chat, $hash);
    if ($silent) return true;
    $u = scrubAdminFromStudentArray(readJson(userFile($hash)));
    $b = readJson(studentDir($hash) . '/below75.json');
    $expired = is_file(studentDir($hash) . '/expired_notice');
    $attLine = isset($b['last_percent'])
        ? number_format((float)$b['last_percent'], 1) . "% ({$b['attended']} / {$b['held']})"
        : 'Not checked yet';
    say("Stealth view active: {$u['roll']}\nUser: {$u['telegram_username']} ({$u['telegram_name']})\nAttendance: $attLine\nSession: " . ($expired ? 'Expired' : 'Active')
        . "\n\nNo login history or notice was recorded.\nUse: attendance, today, attendance report, result\nStudent mode: /student | Admin dashboard: /admin | Exit view: /admin exit");
    return true;
}

function adminCommand($chat, $lower, $rawMessage = '') {
    if ((int)$chat < 0) { say('Please use /admin in a private chat.'); return; }
    $parts = explode(' ', $lower, 3);
    $rawParts = explode(' ', trim($rawMessage !== '' ? $rawMessage : $lower), 3);
    $action = $parts[1] ?? '';
    $arg = trim($parts[2] ?? '');
    $rawArg = trim($rawParts[2] ?? $arg);

    try {
        if ($action === 'exit') {
            clearAdminView($chat);
            say('Exited stealth student view.');
            return;
        }
        if ($action === 'view' || $action === 'open') {
            openStealthAdminView($chat, stripCmdBrackets($arg));
            return;
        }

        if ($action === 'dayorder') {
            $subParts = preg_split('/\s+/', $arg);
            $sub = strtolower((string)($subParts[0] ?? ''));
            if ($sub === 'set') {
                $numRaw = stripCmdBrackets($subParts[1] ?? '');
                $num = ctype_digit($numRaw) ? (int)$numRaw : 0;
                $dateArg = stripCmdBrackets($subParts[2] ?? '');
                $res = applyDayOrderMutation(['op' => 'set_day_order', 'day_order' => $num, 'date' => $dateArg]);
                say($res['message'] . "\nSequence continues automatically on the next conducted class day.");
                sendDayOrderCard(resolveBbaBaDayOrder($dateArg !== '' ? $dateArg : null));
                return;
            }
            if ($sub === 'clear') {
                $res = applyDayOrderMutation(['op' => 'clear_override']);
                say($res['message']);
                return;
            }
            if ($sub === 'noconduct' || $sub === 'holiday') {
                $dateArg = stripCmdBrackets($subParts[1] ?? '');
                $res = applyDayOrderMutation(['op' => 'mark_no_class', 'date' => $dateArg, 'conducted' => false]);
                say($res['message']);
                return;
            }
            if ($sub === 'conducted') {
                $dateArg = stripCmdBrackets($subParts[1] ?? '');
                $res = applyDayOrderMutation(['op' => 'mark_no_class', 'date' => $dateArg, 'conducted' => true]);
                say($res['message']);
                return;
            }
            $resolved = resolveBbaBaDayOrder();
            sendDayOrderCard($resolved);
            $yInfo = $resolved['yesterday_match']
                ? 'Day ' . $resolved['yesterday_match']['day'] . ' (' . implode(', ', $resolved['yesterday_match']['matched']) . ')'
                : ($resolved['yesterday_conducted'] ? 'Conducted (no match)' : 'No classes conducted');
            say("Day Order controls (253301P-253366P)\nYesterday: $yInfo\nClass members registered: {$resolved['class_count']}\n\nExamples:\n/admin dayorder set 4\n/admin dayorder set 4 2026-12-23\n/admin dayorder noconduct 2026-12-23\n/admin dayorder clear\n/admin timetable");
            return;
        }

        if ($action === 'timetable') {
            $rawRest = trim(substr($lower, strlen('/admin timetable')));
            if (preg_match('/^reset$/i', $rawRest)) {
                $res = applyDayOrderMutation(['op' => 'reset_timetable']);
                say($res['message']);
                $resolved = resolveBbaBaDayOrder();
                sendTimetableCard(!empty($resolved['configured']) ? (int)$resolved['day_order'] : null, $resolved);
                return;
            }
            if (preg_match('/^set\s+([<\[0-6\]>]+)\s+([<\[0-6\]>]+)\s+(.+)$/i', $rawArg, $m)) {
                $dayNum = (int)stripCmdBrackets($m[1]);
                $periodNum = (int)stripCmdBrackets($m[2]);
                $partsSet = explode('|', $m[3], 2);
                $codeVal = stripCmdBrackets($partsSet[0]);
                $facVal = isset($partsSet[1]) ? stripCmdBrackets($partsSet[1]) : '';
                $res = applyDayOrderMutation([
                    'op' => 'update_period',
                    'day' => $dayNum,
                    'period' => $periodNum,
                    'code' => $codeVal,
                    'faculty' => $facVal,
                ]);
                say($res['message'] . "\n" . ($codeVal === '-' ? 'Marked as Free.' : $codeVal));
                $resolved = resolveBbaBaDayOrder();
                sendTimetableCard(!empty($resolved['configured']) ? (int)$resolved['day_order'] : null, $resolved);
                return;
            }
            $resolved = resolveBbaBaDayOrder();
            sendTimetableCard(!empty($resolved['configured']) ? (int)$resolved['day_order'] : null, $resolved);
            say("Edit period examples:\n/admin timetable set 1 1 25STMIL241 | GB\nFree slot: /admin timetable set 2 6 -\nReset default: /admin timetable reset");
            return;
        }

        if ($action === 'requests' || $action === 'approvals' || $action === 'pending') {
            adminRequestsCommand($chat, $arg);
            return;
        }
        if ($action === 'approve') {
            adminApproveCommand($chat, $rawArg);
            return;
        }
        if ($action === 'reject' || $action === 'deny') {
            adminRejectCommand($chat, $rawArg);
            return;
        }
        if ($action === 'delete' || $action === 'delete_user' || $action === 'remove') {
            $delRes = adminDeleteAccountByRoll($rawArg);
            say(formatAdminDeleteResult($delRes));
            return;
        }
        if ($action === 'send' || $action === 'send_result' || $action === 'send_results') {
            $rawAfterAction = trim((string)preg_replace('/^\/?admin(?:@\S+)?\s+\S+\s*/i', '', trim($rawMessage !== '' ? $rawMessage : $lower)));
            $semArg = $rawAfterAction;
            if ($action === 'send') {
                if (preg_match('/^results?(?:\s+(.*))?$/is', $rawAfterAction, $sm)) {
                    $semArg = trim((string)($sm[1] ?? ''));
                    adminSendResultsBroadcast($chat, $semArg, true);
                    return;
                }
                say(handleAdminSendPayload($rawAfterAction, '/admin send'));
                return;
            }
            adminSendResultsBroadcast($chat, $semArg, true);
            return;
        }

        if ($action === 'status' || $action === 'state') {
            say(formatBotStateAdminReply(getBotState()));
            return;
        }
        if ($action === 'pause' || $action === 'hold' || $action === 'maintenance') {
            $parsedPause = parseBotPauseArgs($rawArg);
            $newState = setBotState('paused', $parsedPause['duration_sec'], $parsedPause['reason'], 'telegram:' . (string)$chat);
            say(formatBotStateAdminReply($newState));
            return;
        }
        if ($action === 'stop' || $action === 'shutdown' || $action === 'halt') {
            $stopReason = stripCmdBrackets(trim((string)$rawArg));
            $newState = setBotState('stopped', null, $stopReason, 'telegram:' . (string)$chat);
            say(formatBotStateAdminReply($newState));
            return;
        }
        if ($action === 'resume' || $action === 'start' || $action === 'unpause' || $action === 'run') {
            $newState = setBotState('running', null, '', 'telegram:' . (string)$chat);
            say(formatBotStateAdminReply($newState));
            return;
        }

        if ($action === 'analyze' || $action === 'analyse' || $action === 'toppers' || $action === 'class_analysis') {
            adminAnalyzeClassResults($chat, $rawArg, true);
            return;
        }

        $users = adminUsers($action === 'users' || $action === 'user');

        if ($action === '') { adminSummary($users, 'Admin dashboard', true); return; }
        if ($action === 'rolls') { rollList(); return; }
        if ($action === 'monitor') { monitorStatus(); return; }
        if ($action === 'monitoring') {
            $subTokens = preg_split('/\s+/', trim($rawArg), -1, PREG_SPLIT_NO_EMPTY);
            if (!$subTokens) {
                monitorStatus();
                return;
            }
            $firstTok = strtolower(stripCmdBrackets($subTokens[0]));
            if (in_array($firstTok, ['on', 'enable', 'start', 'resume'], true)) {
                setGlobalMonitoringEnabled(true);
                say('✅ Dashboard monitoring (Attendance & Results change alerts) turned ON globally.');
                return;
            }
            if (in_array($firstTok, ['off', 'disable', 'stop', 'pause', 'mute'], true)) {
                setGlobalMonitoringEnabled(false);
                say('⏸ Dashboard monitoring (Attendance & Results change alerts) turned OFF globally. No student will receive automatic change alerts until you run /admin monitoring on.');
                return;
            }
            if (count($subTokens) >= 2) {
                $targetRoll = normalizeRoll(stripCmdBrackets($subTokens[0]));
                $flagTok = strtolower(stripCmdBrackets($subTokens[1]));
                if (!in_array($flagTok, ['on', 'off', 'enable', 'disable', 'start', 'stop', 'mute', 'unmute'], true)) {
                    say("Use:\n/admin monitoring on|off\n/admin monitoring <roll> on|off");
                    return;
                }
                $hash = resolveExistingAccount($chat, $targetRoll);
                if ($hash === null || !is_file(userFile($hash))) {
                    say("No registered student found for roll $targetRoll.");
                    return;
                }
                $enable = in_array($flagTok, ['on', 'enable', 'start', 'unmute'], true);
                setStudentMonitoringEnabled($enable, studentDir($hash));
                say($enable
                    ? "✅ Dashboard monitoring turned ON for $targetRoll (Attendance & Results alerts)."
                    : "⏸ Dashboard monitoring turned OFF for $targetRoll (Attendance & Results alerts).");
                return;
            }
            say("Use:\n/admin monitoring\n/admin monitoring on|off\n/admin monitoring <roll> on|off");
            return;
        }

        if ($action === 'below75') {
            $list = array_values(array_filter($users, function ($u) { return $u['below75']; }));
            if (!$list) { say('No students are currently below ' . MIN_PERCENT . '% attendance.'); return; }
            usort($list, function ($a, $b) { return ($a['attendance_pct'] ?? 0) <=> ($b['attendance_pct'] ?? 0); });
            $today = (new DateTime('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            $lines = [];
            foreach ($list as $u) {
                $reminded = ($u['last_alert_date'] ?? '') === $today ? 'Reminded today' : 'Pending 7 AM';
                $daysPlan = consecutiveDaysNeededFromTimetable($u['classes_needed'], $u['roll'] ?? '');
                $daysTag = $daysPlan ? " | {$daysPlan['short_label']}" : '';
                $lines[] = "{$u['roll']} ({$u['username']}) - " . number_format($u['attendance_pct'] ?? 0, 1) . "% | Need {$u['classes_needed']} classes$daysTag | $reminded";
            }
            foreach (array_chunk($lines, 25) as $part) {
                say('BELOW ' . MIN_PERCENT . '% ATTENDANCE (' . count($list) . ")\n\n" . implode("\n", $part));
            }
            return;
        }

        if ($action === 'users') {
            if (!$users) { say('No logged-in users.'); return; }
            $pages = (int)ceil(count($users) / ADMIN_PER_PAGE);
            $page = min($pages, max(1, (int)$arg));
            $part = array_slice($users, ($page - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
            $text = "USERS - page $page of $pages (total " . count($users) . ")\n\n"
                . implode("\n\n", array_map('adminLine', $part));
            if ($page < $pages) $text .= "\n\nNext: /admin users " . ($page + 1);
            say($text);
            return;
        }

        if ($action === 'user') {
            $roll = normalizeRoll(stripCmdBrackets($arg));
            if ($roll === '') { say('Use: /admin user 253337P'); return; }
            $found = false;
            foreach ($users as $u) {
                if (strcasecmp($u['roll'], $roll) !== 0) continue;
                $found = true;
                $created = adminToIst($u['created']);
                $chatLines = [];
                foreach ($u['profiles'] as $p) {
                    $chatLines[] = "- {$p['chat']} | {$p['username']} | {$p['name']} (last: {$p['last']})";
                }
                say(adminLine($u)
                    . "\nRegistered/renewed: " . ($created ? $created->format('Y-m-d H:i:s') : 'Unknown')
                    . "\nLast login: " . $u['login']
                    . "\nLogin count: " . $u['count']
                    . "\n\nLinked chats ({$u['device_count']}):\n" . implode("\n", $chatLines));
            }
            if (!$found) say('No student found with that roll number.');
            return;
        }

        if ($action === 'expired') {
            $list = array_values(array_filter($users, function ($u) { return $u['expired']; }));
            if (!$list) { say('No expired sessions detected.'); return; }
            foreach (array_chunk($list, ADMIN_PER_PAGE) as $part)
                say('EXPIRED SESSIONS (' . count($list) . ")\n\n" . implode("\n\n", array_map('adminLine', $part)));
            return;
        }

        say("Unknown admin command.\n/admin\n" . adminHelp());
    } catch (InvalidArgumentException $e) {
        say($e->getMessage());
    } catch (Throwable $e) {
        logBotError('admin', $e);
        say('Could not load the admin dashboard.');
    }
}

function userFile($hash) { return baseDir() . '/users/' . $hash . '.json'; }
function studentDir($hash) { return baseDir() . '/student_data/' . $hash; }
function ensureStudentDir($hash) {
    $dir = studentDir($hash);
    if (!is_dir($dir)) mkdir($dir, 0700, true);
    return $dir;
}
function removeDirFiles($dir) {
    if (!is_dir($dir)) return;
    foreach (glob($dir . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
    @rmdir($dir);
}

function encryptionKey() {
    // Uses existing config secrets; no additional APP_KEY constant is required.
    return hash('sha256', TELEGRAM_TOKEN . '|PBSCERP-BOT-COOKIE-ENCRYPTION', true);
}
function encryptCookie($cookie) {
    $key = encryptionKey(); $iv = random_bytes(12); $tag = '';
    $cipher = openssl_encrypt($cookie, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($cipher === false) throw new Exception('Could not encrypt the ERP session cookie.');
    return base64_encode($iv . $tag . $cipher);
}
function decryptCookie($packed) {
    $raw = base64_decode((string)$packed, true);
    if ($raw === false || strlen($raw) < 29) throw new Exception('Saved ERP session is damaged. Please register again with /start.');
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', encryptionKey(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    if ($plain === false) throw new Exception('Could not decrypt saved session. Check TELEGRAM_TOKEN in config.php.');
    return $plain;
}
function rollPromptText() {
    return "<b>🚨 ACTION REQUIRED!</b>\n\n👇 <b>ENTER YOUR ROLL NUMBER TO ACTIVATE YOUR ACCOUNT.</b>";
}
function commandsText($roll = '') {
    $extra = ($roll === '' || isBbaBaRoll($roll))
        ? "\n📋 /day_order – Check day order\n🕒 /timetable – View your timetable"
        : '';
    return "📌 <b>AVAILABLE COMMANDS</b>\n"
        . "━━━━━━━━━━━━━━━━━━\n\n"
        . "📊 /result – Check your semester results\n"
        . "📚 /result_sem3 – Check Semester 3 results\n"
        . "📖 /result_all – Full per-semester result breakdown\n"
        . "🧮 /gpa / /cgpa – Overall all-semesters summary card\n"
        . "📅 /attendance – Check attendance\n"
        . "📆 /today – Today's attendance report\n"
        . "📈 /attendance_report – Detailed attendance report\n"
        . "🎯 /target – Check attendance target (76–100%)\n"
        . "🔔 /monitor_on – Enable automatic updates\n"
        . "🔕 /monitor_off – Disable notifications"
        . $extra . "\n"
        . "🚪 /logout – Log out or switch to another account\n"
        . "🗑️ /delete – Delete the current account's saved data\n\n"
        . "Developed by Chandu Akoju\nFor any queries: @ChanduAkoju01\n© PBSCERP Bot";
}
function welcomeText($roll, $isFirstRegistration = false) {
    $monStatus = (!isGlobalMonitoringEnabled() ? 'OFF (paused globally by admin)' : (isStudentMonitoringEnabled() ? 'ON' : 'OFF'));
    $greeting = $isFirstRegistration
        ? "👋 <b>Welcome to PBSCERP Bot!</b> 🎓"
        : "👋 <b>Welcome back to PBSCERP Bot!</b>";
    $safeRoll = escHtml($roll);
    $autoNote = $isFirstRegistration
        ? "\n\n🔔 <b>Automatic notifications:</b>\nWhenever your ERP dashboard attendance or results data changes, the bot will automatically notify you (toggle anytime with /monitor_on / /monitor_off)."
        : '';
    return "$greeting\n"
        . "Roll No: <code>$safeRoll</code>\n\n"
        . "Dashboard monitoring (Attendance &amp; Results alerts): <b>" . escHtml($monStatus) . "</b>\n"
        . "Use /monitor_off or /monitor_on anytime."
        . $autoNote
        . "\n\n" . commandsText($roll);
}
function introText() {
    return "👋 <b>Welcome to PBSCERP Bot!</b>\n\n"
        . "Your Student Attendance &amp; Results Assistant.\n\n"
        . "🔔 <b>Automatic notifications:</b>\n"
        . "Whenever your ERP dashboard attendance or results data changes, the bot can automatically notify you (toggle anytime with /monitor_on / /monitor_off).\n\n"
        . commandsText();
}

function currentUser($chat) {
    $map = readJson(baseDir() . '/chat_users.json');
    return $map[(string)$chat] ?? null;
}
function setCurrentUser($chat, $hash) {
    $chatKey = (string)$chat;
    updateJson(baseDir() . '/chat_users.json', function (array &$map) use ($chatKey, $hash) {
        $map[$chatKey] = $hash;
    });
}
function removeCurrentUser($chat) {
    $chatKey = (string)$chat;
    $remaining = 0;
    updateJson(baseDir() . '/chat_users.json', function (array &$map) use ($chatKey, &$remaining) {
        $hash = $map[$chatKey] ?? null;
        unset($map[$chatKey]);
        if ($hash !== null) {
            foreach ($map as $h) if ($h === $hash) $remaining++;
        }
    });
    return $remaining;
}
function clearState($chat) {
    $chatKey = (string)$chat;
    updateJson(baseDir() . '/states.json', function (array &$states) use ($chatKey) {
        unset($states[$chatKey]);
    });
}
function setState($chat, array $state) {
    $chatKey = (string)$chat;
    updateJson(baseDir() . '/states.json', function (array &$states) use ($chatKey, $state) {
        $states[$chatKey] = $state;
    });
}
function loadStudent($hash) {
    $f = userFile($hash); if (!is_file($f)) throw new Exception('Student registration was not found. Send /start to register again.');
    $u = readJson($f); if (empty($u['cookie_enc'])) throw new Exception('Saved ERP session is missing. Send /start to register again.');
    return $u;
}
function bindContext($chat, $hash) {
    global $CURRENT_CHAT, $CURRENT_CHATS, $CURRENT_COOKIE, $CURRENT_USER_DIR;
    $u = loadStudent($hash);
    $CURRENT_CHAT = $chat;
    $CURRENT_CHATS = null; // direct replies go only to the requesting chat
    $CURRENT_COOKIE = decryptCookie($u['cookie_enc']);
    $CURRENT_USER_DIR = ensureStudentDir($hash);
    return $u;
}
function bindBroadcastContext(array $chats, $hash) {
    global $CURRENT_CHAT, $CURRENT_CHATS, $CURRENT_COOKIE, $CURRENT_USER_DIR;
    $u = loadStudent($hash);
    $CURRENT_CHATS = array_values(array_unique(array_map('strval', $chats)));
    $CURRENT_CHAT = $CURRENT_CHATS[0] ?? null;
    $CURRENT_COOKIE = decryptCookie($u['cookie_enc']);
    $CURRENT_USER_DIR = ensureStudentDir($hash);
    return $u;
}

// Shared account key derived from the normalized roll number so multiple Telegram chats share one ERP session.
function normalizeRoll($roll) { return strtoupper(preg_replace('/\s+/', '', (string)$roll)); }
function accountHash($roll) { return hash('sha256', normalizeRoll($roll)); }
function legacyRollHash($chat, $roll) { return hash('sha256', $chat . '|' . normalizeRoll($roll)); }

function copyStudentFiles($oldHash, $newHash) {
    $oldDir = studentDir($oldHash);
    if (!is_dir($oldDir)) return;
    $newDir = ensureStudentDir($newHash);
    foreach (glob($oldDir . '/*') ?: [] as $src) {
        if (!is_file($src)) continue;
        $base = basename($src);
        if (substr($base, -5) === '.lock' || substr($base, -4) === '.tmp') continue;
        $dst = $newDir . '/' . $base;
        if (!is_file($dst)) @copy($src, $dst);
    }
}

function migrateLegacyHashToShared($oldHash, $roll) {
    $normalized = normalizeRoll($roll);
    $newHash = accountHash($normalized);
    if ($oldHash === $newHash) return $newHash;
    $oldFile = userFile($oldHash);
    if (!is_file($oldFile)) return null;

    $oldData = readJson($oldFile);
    if (empty($oldData['cookie_enc'])) return null;

    $newFile = userFile($newHash);
    $migrated = false;
    updateJson($newFile, function (array &$target) use ($oldData, $normalized, &$migrated) {
        if (empty($target['cookie_enc'])) {
            $target = $oldData;
            $target['roll'] = $normalized;
            $migrated = true;
        } else {
            // Merge legacy linked_chats metadata if present.
            if (!isset($target['linked_chats']) || !is_array($target['linked_chats'])) $target['linked_chats'] = [];
            if (is_array($oldData['linked_chats'] ?? null)) {
                foreach ($oldData['linked_chats'] as $cid => $meta) {
                    if (!isset($target['linked_chats'][$cid])) $target['linked_chats'][$cid] = $meta;
                }
            }
            $oldCreated = strtotime($oldData['created_at'] ?? '') ?: 0;
            $newCreated = strtotime($target['created_at'] ?? '') ?: 0;
            if ($oldCreated > $newCreated) {
                $target['cookie_enc'] = $oldData['cookie_enc'];
                $target['created_at'] = $oldData['created_at'];
                $migrated = true;
            }
        }
        if (!empty($oldData['telegram_chat_id']) && !isset($target['linked_chats'][(string)$oldData['telegram_chat_id']])) {
            $cid = (string)$oldData['telegram_chat_id'];
            $target['linked_chats'][$cid] = [
                'telegram_chat_id' => $cid,
                'telegram_username' => $oldData['telegram_username'] ?? '(no username)',
                'telegram_name' => $oldData['telegram_name'] ?? '(not provided)',
                'logged_in_at' => $oldData['logged_in_at'] ?? indiaNow(),
                'last_activity_at' => $oldData['last_activity_at'] ?? indiaNow(),
                'login_count' => (int)($oldData['login_count'] ?? 1),
            ];
        }
    });

    if ($migrated) copyStudentFiles($oldHash, $newHash);

    // Repoint every chat_users.json entry that referenced the legacy hash.
    $oldStillUsed = false;
    updateJson(baseDir() . '/chat_users.json', function (array &$map) use ($oldHash, $newHash, &$oldStillUsed) {
        foreach ($map as $cid => $h) {
            if ($h === $oldHash) $map[$cid] = $newHash;
        }
        foreach ($map as $h) if ($h === $oldHash) $oldStillUsed = true;
    });

    if (!$oldStillUsed) {
        @unlink($oldFile);
        @unlink($oldFile . '.lock');
        removeDirFiles(studentDir($oldHash));
    }
    return $newHash;
}

// Resolves an existing shared account for a roll number, migrating any legacy per-chat record automatically.
function resolveExistingAccount($chat, $roll) {
    $normalized = normalizeRoll($roll);
    $sharedHash = accountHash($normalized);
    if (is_file(userFile($sharedHash))) {
        $u = readJson(userFile($sharedHash));
        if (!empty($u['cookie_enc'])) return $sharedHash;
    }

    // Check this chat's legacy hash first.
    $ownLegacy = legacyRollHash($chat, $normalized);
    if (is_file(userFile($ownLegacy))) {
        $migrated = migrateLegacyHashToShared($ownLegacy, $normalized);
        if ($migrated) return $migrated;
    }

    // Scan existing legacy user files for the same normalized roll (e.g., registered from another Telegram account before upgrade).
    $bestHash = null;
    $bestTime = -1;
    foreach (glob(baseDir() . '/users/*.json') ?: [] as $file) {
        $hash = basename($file, '.json');
        if ($hash === $sharedHash) continue;
        $u = readJson($file);
        if (empty($u['cookie_enc']) || normalizeRoll($u['roll'] ?? '') !== $normalized) continue;
        $ts = strtotime($u['created_at'] ?? '') ?: 0;
        if ($ts >= $bestTime) {
            $bestTime = $ts;
            $bestHash = $hash;
        }
    }
    if ($bestHash !== null) {
        return migrateLegacyHashToShared($bestHash, $normalized);
    }
    return null;
}

function askStart($chat) {
    clearState($chat);
    setState($chat, ['step' => 'roll']);
    sayHtml(rollPromptText());
}

function processCommand($chat, $message, array $from = []) {
    global $CURRENT_CHAT, $CURRENT_CHATS, $CURRENT_COOKIE, $CURRENT_USER_DIR;
    $CURRENT_CHAT = $chat;
    $CURRENT_CHATS = null;
    $isAdm = isAdmin($from);
    $rawOriginalMessage = trim((string)$message);
    // Normalize command case and repeated whitespace so mixed-case inputs work.
    $message = preg_replace('/\s+/u', ' ', $rawOriginalMessage);
    $lower = strtolower($message);
    // Telegram may append @BotUsername to slash commands; ignore it.
    $lower = preg_replace('/^(\/[^\s@]+)@[^\s]+/', '$1', $lower);
    if ($isAdm) {
        captureAdminChat($chat, $from);
        purgeAdminFromLegacyRecords($chat);
        maybeSendAdminOnlineBriefing($chat, $lower);
    }

    if (preg_match('/^\/?admin(\s|$)/', $lower)) {
        // Without a webhook secret, anyone could fake the admin's username.
        if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) {
            say('Admin commands are disabled until WEBHOOK_SECRET is set.');
            return;
        }
        if (!$isAdm) { say('⛔ This dashboard is restricted to the bot administrator.'); return; }
        adminCommand($chat, $lower, $rawOriginalMessage);
        return;
    }

    if (preg_match('/^\/?analy[sz]e(?:@\S+)?(?:\s+|$)/i', $lower)) {
        if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) {
            say('Admin commands are disabled until WEBHOOK_SECRET is set.');
            return;
        }
        if (!$isAdm) { say('⛔ This command is restricted to the bot administrator.'); return; }
        if ((int)$chat < 0) { say('Please use /analyze in a private chat.'); return; }
        $analyzeArg = trim((string)preg_replace('/^\/?analy[sz]e(?:@\S+)?\s*/i', '', $rawOriginalMessage));
        adminAnalyzeClassResults($chat, $analyzeArg, true);
        return;
    }

    if (preg_match('/^\/?send(?:\s+|_)result(?:s)?(?:\s+|$)/i', $lower)) {
        if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) {
            say('Admin commands are disabled until WEBHOOK_SECRET is set.');
            return;
        }
        if (!$isAdm) { say('⛔ This command is restricted to the bot administrator.'); return; }
        if ((int)$chat < 0) { say('Please use /send result in a private chat.'); return; }
        $semArg = trim((string)preg_replace('/^\/?send(?:\s+|_)result(?:s)?\s*/i', '', $message));
        adminSendResultsBroadcast($chat, stripCmdBrackets($semArg), true);
        return;
    }

    if (preg_match('/^\/send(?:\s+|$)/i', $lower)) {
        if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) {
            say('Admin commands are disabled until WEBHOOK_SECRET is set.');
            return;
        }
        if (!$isAdm) { say('⛔ This command is restricted to the bot administrator.'); return; }
        if ((int)$chat < 0) { say('Please use /send in a private chat.'); return; }
        $rawSendPayload = trim((string)preg_replace('/^\/send(?:@\S+)?\s*/i', '', $rawOriginalMessage));
        say(handleAdminSendPayload($rawSendPayload, '/send'));
        return;
    }

    if (preg_match('/^\/?student(\s|$)/', $lower)) {
        if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) {
            say('Admin commands are disabled until WEBHOOK_SECRET is set.');
            return;
        }
        if (!$isAdm) { say('⛔ This command is restricted to the bot administrator.'); return; }
        if ((int)$chat < 0) { say('Please use /student in a private chat.'); return; }
        clearState($chat);
        $parts = explode(' ', $lower, 2);
        $arg = trim($parts[1] ?? '');
        if ($arg !== '') {
            if (openStealthAdminView($chat, $arg, true)) {
                $viewHash = getAdminView($chat);
                $u = $viewHash ? scrubAdminFromStudentArray(readJson(userFile($viewHash))) : [];
                $roll = $u['roll'] ?? normalizeRoll($arg);
                sayHtml(welcomeText($roll) . "\n\nStudent mode active (stealth — no login history recorded).\nSend /admin to return to Admin Dashboard.");
            }
            return;
        }
        $viewHash = getAdminView($chat);
        if ($viewHash && is_file(userFile($viewHash))) {
            $u = scrubAdminFromStudentArray(readJson(userFile($viewHash)));
            $roll = $u['roll'] ?? '(unknown)';
            sayHtml(welcomeText($roll) . "\n\nStudent mode active (stealth — no login history recorded).\nSend /admin to return to Admin Dashboard.");
            return;
        }
        if ($viewHash) clearAdminView($chat);
        setState($chat, ['step' => 'roll']);
        sayHtml(introText() . "\n\nStudent mode (admin stealth): <b>Enter a full roll number to open a student dashboard.</b>\nSend /admin anytime to return to Admin Dashboard.");
        return;
    }

    if (preg_match('/^\/(pause|stop|resume)(?:@\S+)?(?:\s+(.*))?$/i', $lower, $bcm)) {
        if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) {
            say('Admin commands are disabled until WEBHOOK_SECRET is set.');
            return;
        }
        if (!$isAdm) { say('⛔ This command is restricted to the bot administrator.'); return; }
        $bcAction = strtolower($bcm[1]);
        $bcRawArg = trim((string)preg_replace('/^\/(?:pause|stop|resume)(?:@\S+)?\s*/i', '', $rawOriginalMessage));
        if ($bcAction === 'pause') {
            $parsedPause = parseBotPauseArgs($bcRawArg);
            $newState = setBotState('paused', $parsedPause['duration_sec'], $parsedPause['reason'], 'telegram:' . (string)$chat);
            say(formatBotStateAdminReply($newState));
        } elseif ($bcAction === 'stop') {
            $newState = setBotState('stopped', null, stripCmdBrackets($bcRawArg), 'telegram:' . (string)$chat);
            say(formatBotStateAdminReply($newState));
        } else {
            $newState = setBotState('running', null, '', 'telegram:' . (string)$chat);
            say(formatBotStateAdminReply($newState));
        }
        return;
    }

    // Pause / stop gate: admins always bypass so they can inspect or run /admin resume anytime.
    if (!$isAdm) {
        $botState = getBotState();
        if ($botState['mode'] !== 'running') {
            say(formatBotStateMessageForUser($botState));
            return;
        }
    }

    if ($lower === '/start') {
        if ($isAdm) {
            clearState($chat);
            $viewHash = getAdminView($chat);
            if ($viewHash && is_file(userFile($viewHash))) {
                $u = scrubAdminFromStudentArray(readJson(userFile($viewHash)));
                say("Admin stealth mode active.\nCurrently inspecting: " . ($u['roll'] ?? '(unknown)') . "\nUse: attendance, today, attendance report, result\nOr /student, /admin, /admin view <roll>, /admin exit");
            } else {
                if ($viewHash) clearAdminView($chat);
                sayHtml("Welcome back, Admin.\nUse /admin for Admin Dashboard, /student for Student Mode, /admin view &lt;roll&gt; to inspect any student invisibly, or <b>send any roll number</b> to inspect/register.");
                setState($chat, ['step' => 'roll']);
            }
            return;
        }
        // Returning users keep their saved roll number and encrypted ERP session.
        $savedHash = currentUser($chat);
        if ($savedHash) {
            try {
                // Transparently upgrade legacy per-chat hash to the shared roll hash.
                $existing = readJson(userFile($savedHash));
                if (!empty($existing['roll'])) {
                    $sharedHash = accountHash($existing['roll']);
                    if ($savedHash !== $sharedHash) {
                        $migrated = migrateLegacyHashToShared($savedHash, $existing['roll']);
                        if ($migrated) $savedHash = $migrated;
                    }
                }
                $student = bindContext($chat, $savedHash);
                updateLastActivity($chat, $savedHash, $from);
                clearState($chat);
                $attUrl = botPages()['Attendance'];
                if ($attUrl) {
                    try {
                        getTables($attUrl, true); // is the saved cookie still valid?
                        @unlink(studentDir($savedHash) . '/expired_notice');
                        clearAdminExpiredAlert($savedHash);
                    } catch (Exception $e) {
                        if (!isExpired($e)) throw $e;
                        touch(studentDir($savedHash) . '/expired_notice');
                        notifyAdminExpired($savedHash, $student['roll'] ?? '(unknown)', $e->getMessage());
                        setState($chat, ['step' => 'roll']);
                        sayHtml("Your ERP session expired and could not be renewed automatically.\n\n" . rollPromptText());
                        return;
                    }
                }
                $activeRoll = (string)($student['roll'] ?? '');
                sayHtml("🎓 <b>Roll No:</b> <code>" . escHtml($activeRoll) . "</code>\nYour student dashboard is ready.");
                sayHtml(welcomeText($activeRoll));
            } catch (Exception $e) {
                logBotError('returning user session', $e);
                say(failText($e));
            }
        } else {
            $acCheck = ensureAccessBaseline();
            $pendingReq = getPendingRequestForChat($chat, $acCheck);
            if ($pendingReq !== null) {
                clearState($chat);
                say(accessPendingUserMessage($pendingReq));
                return;
            }
            $cooldown = getActiveCooldown($chat, $acCheck);
            if ($cooldown !== null) {
                clearState($chat);
                say(accessCooldownUserMessage($cooldown));
                return;
            }
            askStart($chat);
        }
        return;
    }
    if ($lower === '/logout' || $lower === 'logout') {
        clearState($chat);
        if ($isAdm) {
            clearAdminView($chat);
            say("Exited stealth view without affecting any student session.\nUse /admin or /admin view <roll>.");
            return;
        }
        $hash = currentUser($chat);
        if (!$hash) { say('You are not logged in. Send /start to log in.'); return; }
        $roll = readJson(userFile($hash))['roll'] ?? '';
        $remaining = removeCurrentUser($chat);
        removeLinkedChat($chat, $hash);
        setState($chat, ['step' => 'roll']);
        if ($remaining > 0) {
            sayHtml("Logged out of " . escHtml($roll) . " on this chat. Alerts are paused here, while $remaining other linked chat(s) remain active.\n\n" . rollPromptText());
        } else {
            sayHtml("Logged out of " . escHtml($roll) . ". Alerts for this account are paused.\n\n" . rollPromptText());
        }
        return;
    }
    if (preg_match('/^\/delete\s+(.+)$/i', $lower)) {
        if (!$isAdm) {
            say('⛔ Deleting another account is restricted to the bot administrator. Use /delete with no roll number to delete your own account.');
            return;
        }
        if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) {
            say('Admin commands are disabled until WEBHOOK_SECRET is set.');
            return;
        }
        if ((int)$chat < 0) { say('Please use /delete <roll> in a private chat.'); return; }
        $rollArg = trim((string)preg_replace('/^\/delete(?:@\S+)?\s+/i', '', $message));
        $delRes = adminDeleteAccountByRoll($rollArg);
        say(formatAdminDeleteResult($delRes));
        return;
    }
    if ($lower === '/delete') {
        clearState($chat);
        if ($isAdm) {
            clearAdminView($chat);
            say('Admin safety guard: /delete only clears your stealth view and never deletes a student account.');
            return;
        }
        $hash = currentUser($chat);
        if (!$hash) { say('You are not logged in. Log in to the account you want to delete first.'); return; }
        $roll = readJson(userFile($hash))['roll'] ?? '';
        $remaining = removeCurrentUser($chat);
        if ($remaining === 0) {
            $userPath = userFile($hash);
            @unlink($userPath);
            @unlink($userPath . '.lock');
            removeDirFiles(studentDir($hash));
            clearAdminExpiredAlert($hash);
            say("This account's saved data has been deleted. Send /start to log in.");
        } else {
            removeLinkedChat($chat, $hash);
            say("This chat has been unlinked from $roll. Because $remaining other linked chat(s) are still active, the shared account data was kept. Send /start to log in again.");
        }
        return;
    }

    $state = readJson(baseDir() . '/states.json')[(string)$chat] ?? null;
    if ($state && in_array($state['step'] ?? '', ['roll', 'password'], true)) {
        $rawRoll = trim($message);
        $roll = normalizeRoll($rawRoll);
        if (strlen($roll) < 4 || strlen($roll) > 40) { sayHtml('⚠️ <b>Please enter a valid full roll number.</b>'); return; }
        $existingHash = resolveExistingAccount($chat, $roll);

        // Admin stealth inspection: ALWAYS reuse student's permanent cookie without touching login history or notices.
        if ($isAdm && $existingHash !== null) {
            clearState($chat);
            openStealthAdminView($chat, $roll);
            return;
        }

        if (!$isAdm && $existingHash !== null && in_array((string)$chat, linkedChatsForHash($existingHash), true)) {
            // This student chat is already linked - just resume.
            clearState($chat);
            try {
                $student = bindContext($chat, $existingHash);
                updateLastActivity($chat, $existingHash, $from);
                $attUrl = botPages()['Attendance'];
                if ($attUrl) getTables($attUrl);
                @unlink(studentDir($existingHash) . '/expired_notice');
                clearAdminExpiredAlert($existingHash);
                $activeRoll = (string)($student['roll'] ?? $roll);
                sayHtml("🎓 <b>Roll No:</b> <code>" . escHtml($activeRoll) . "</code>\nYour student dashboard is ready.");
                sayHtml(welcomeText($activeRoll));
            } catch (Throwable $e) {
                logBotError('command', $e);
                if (isExpired($e)) {
                    touch(studentDir($existingHash) . '/expired_notice');
                    notifyAdminExpired($existingHash, $roll, $e->getMessage());
                }
                say(failText($e));
            }
            return;
        }

        // New user approval gate: grandfathered chats/rolls and admin-approved (chat, roll) pairs pass straight through.
        if (!$isAdm && !isGrandfatheredAccess($chat, $roll) && !hasApprovedAccess($chat, $roll)) {
            $reqResult = createAccessRequest($chat, $roll, $rawRoll, $from);
            clearState($chat);
            if (($reqResult['status'] ?? '') === 'cooldown') {
                say(accessCooldownUserMessage($reqResult['cooldown']));
            } elseif (($reqResult['status'] ?? '') === 'already_pending') {
                say(accessPendingUserMessage($reqResult['request']));
            } elseif (($reqResult['status'] ?? '') === 'created') {
                notifyAdminAccessRequest($reqResult['request']);
                say(accessPendingUserMessage($reqResult['request']));
            } else {
                say('Could not submit your access request right now. Please try again shortly.');
            }
            return;
        }

        // Use the exact roll number sent by the user as both roll number and password (no separate password prompt).
        $password = $rawRoll;
        $hash = $existingHash ?? accountHash($roll);
        $CURRENT_USER_DIR = ensureStudentDir($hash);
        $previouslyLinked = linkedChatsForHash($hash);
        $wasAlreadyLinked = in_array((string)$chat, $previouslyLinked, true);
        $loginSucceeded = false;
        $loginDiag = null;
        sendTypingAction($chat);
        try {
            $usedRoll = null;
            $usedPassword = null;
            $usedExtra = null;
            $existingRec = readJson(userFile($hash));
            $savedExtra = is_array($existingRec['login_extra'] ?? null) ? $existingRec['login_extra'] : [];
            $cookie = erpLogin($roll, $password, $rawRoll, $usedRoll, $usedPassword, $savedExtra, $usedExtra, $loginDiag);
            $loginSucceeded = true;
            $CURRENT_COOKIE = $cookie;
            $hadExpired = is_file($CURRENT_USER_DIR . '/expired_notice');
            $cookieEnc = encryptCookie($cookie);
            $passwordEnc = encryptCookie($usedPassword !== null ? $usedPassword : $password);
            $loginRoll = $usedRoll !== null ? $usedRoll : $roll;
            $createdAt = date('c');
            updateJson(userFile($hash), function (array &$record) use ($roll, $loginRoll, $usedExtra, $cookieEnc, $passwordEnc, $createdAt) {
                $record['roll'] = $roll;
                $record['login_roll'] = $loginRoll;
                if (is_array($usedExtra)) $record['login_extra'] = $usedExtra;
                $record['cookie_enc'] = $cookieEnc;
                $record['password_enc'] = $passwordEnc;
                if (empty($record['created_at'])) $record['created_at'] = $createdAt;
            });
            @unlink($CURRENT_USER_DIR . '/expired_notice');
            @unlink($CURRENT_USER_DIR . '/status.json');
            clearAdminExpiredAlert($hash);
            clearState($chat);
            if ($isAdm) {
                setAdminView($chat, $hash);
                sayHtml("Student mode active for <code>" . escHtml($roll) . "</code> (stealth — no login history recorded).\n\n" . welcomeText($roll) . "\n\nSend /admin to return to Admin Dashboard or /admin exit to leave stealth view.");
            } else {
                setCurrentUser($chat, $hash);
                saveLoginDetails($chat, $hash, $from, true);
                if (hasApprovedAccess($chat, $roll)) markApprovedAccessActivated($chat, $roll);
                // Confirm registration with roll number first, then send welcome + highlighted commands.
                sayHtml("✅ <b>Registration successful</b>\n\n🎓 <b>Roll No:</b> <code>" . escHtml($roll) . "</code>\nYour roll number is saved securely. You won't be asked again - the bot renews your session automatically whenever it expires.");
                sayHtml(welcomeText($roll, true));
                if (!$wasAlreadyLinked && $previouslyLinked) {
                    notifyOtherLinkedChats($hash, $chat, $from, $roll);
                }
                if ($hadExpired) {
                    foreach (linkedChatsForHash($hash) as $otherChat) {
                        if ((string)$otherChat === (string)$chat) continue;
                        sayTo($otherChat, "✅ The ERP session for $roll was refreshed. Automatic alerts have resumed.");
                    }
                }
            }
            // Queue parallel cache warmup so the student's very first command responds instantly (<1s).
            $warmUrls = array_values(array_filter(botPages()));
            if ($warmUrls) queueDeferredRefresh($hash, $cookie, $CURRENT_USER_DIR, $warmUrls);
        } catch (Throwable $e) {
            logBotError('registration', $e);
            setState($chat, ['step' => 'roll']);
            $msg = $e->getMessage();
            if ($loginSucceeded) {
                $reply = 'Your login worked, but I could not load your ERP report pages right now. Please try again shortly.';
            } elseif (strpos($msg, 'ERP login failed: password change required') === 0) {
                $reply = 'Your login worked, but the ERP requires you to change your default password on the website first.';
            } elseif (strpos($msg, 'ERP login failed: captcha') === 0) {
                $reply = 'Registration could not be completed because the ERP login page requires a CAPTCHA.';
            } elseif (strpos($msg, 'ERP login failed: batch') === 0) {
                $reply = 'Registration could not be completed because the ERP rejected the batch year selection. Please check server logs or LOGIN_EXTRA_FIELDS in config.php.';
            } elseif (strpos($msg, 'ERP login failed: no HTML login form') === 0) {
                $reply = 'Registration could not be completed because the configured LOGIN_URL did not return a standard HTML login form. Please check config.php.';
            } elseif (strpos($msg, 'ERP login failed') === 0) {
                $reply = 'Registration could not be completed. The ERP rejected that roll number. <b>Please double-check your roll number and try again.</b>';
            } else {
                $reply = 'Registration could not reach the ERP right now. Please try again in a moment.';
            }
            if ($isAdm && is_array($loginDiag)) {
                $diagBlock = "\n\n[Admin debug]\nURL: {$loginDiag['url']}\nForm: {$loginDiag['form']}\nFields: {$loginDiag['fields']}\nBatches tried: {$loginDiag['batch_tried']}\nERP reply: {$loginDiag['err']}";
                $reply .= (strpos($reply, '<b>') !== false) ? escHtml($diagBlock) : $diagBlock;
            }
            say($reply, strpos($reply, '<b>') !== false ? 'HTML' : null);
        }
        return;
    }

    // Resolve active student account: admin uses isolated admin_view.json (zero trace).
    $hash = $isAdm ? getAdminView($chat) : currentUser($chat);
    if (!$hash) {
        if ($isAdm) {
            say("No student selected.\nUse /admin for Admin Dashboard, /student for Student Mode, or /admin view <roll> to inspect a student invisibly.");
            return;
        }
        $acCheck = ensureAccessBaseline();
        $pendingReq = getPendingRequestForChat($chat, $acCheck);
        if ($pendingReq !== null) {
            say(accessPendingUserMessage($pendingReq));
            return;
        }
        $cooldown = getActiveCooldown($chat, $acCheck);
        if ($cooldown !== null) {
            say(accessCooldownUserMessage($cooldown));
            return;
        }
        askStart($chat);
        return;
    }
    try {
        $activeStudent = bindContext($chat, $hash);
        if (!$isAdm) updateLastActivity($chat, $hash, $from);
    } catch (Throwable $e) {
        logBotError('student session', $e);
        say($isAdm ? 'Could not load that student session.' : 'Your ERP session could not be verified. Please use /start to register again.');
        return;
    }

    if ($lower === 'results' || $lower === '/result' || $lower === '/results') $lower = 'result';
    if ($lower === '/attendance') $lower = 'attendance';
    if ($lower === '/today') $lower = 'today';
    if ($lower === 'attendance report' || $lower === '/attendance_report' || $lower === '/attendance report') $lower = 'attendance report';
    $pages = botPages();
    $handleCmdError = function (Throwable $e) use ($hash, $activeStudent) {
        logBotError('command', $e);
        if (isExpired($e)) {
            touch(studentDir($hash) . '/expired_notice');
            notifyAdminExpired($hash, $activeStudent['roll'] ?? '(unknown)', $e->getMessage());
        }
        say(failText($e));
    };
    $isLiveRefresh = (bool)preg_match('/(?:^|[\s_])(live|fresh|refresh)(?:$|[\s_])/i', $lower);
    if ($lower === 'today' || $lower === 'today live' || $lower === 'today refresh') {
        try {
            $cachePath = botDir() . '/cache_' . hash('sha256', $pages['Attendance']) . '.json';
            if ($isLiveRefresh || !is_file($cachePath)) sendTypingAction($chat);
            $tables = getTables($pages['Attendance'], $isLiveRefresh, !$isLiveRefresh, TODAY_CACHE_SECONDS, $hash);
            clearAdminExpiredAlert($hash);
            sendTodayAttendance($tables);
        } catch (Throwable $e) { $handleCmdError($e); }
        return;
    }
    if ($lower === 'attendance' || $lower === 'attendance live' || $lower === 'attendance refresh') {
        try {
            $cachePath = botDir() . '/cache_' . hash('sha256', $pages['Attendance']) . '.json';
            if ($isLiveRefresh || !is_file($cachePath)) sendTypingAction($chat);
            $tables = getTables($pages['Attendance'], $isLiveRefresh, !$isLiveRefresh, CACHE_SECONDS, $hash);
            recordHistory($tables);
            clearAdminExpiredAlert($hash);
            foreach ($tables as $t) if (isAttendance($t)) sendReport('Attendance', $t);
        } catch (Throwable $e) { $handleCmdError($e); }
        return;
    }
    if ($lower === 'attendance report' || $lower === 'attendance report live' || $lower === 'attendance report refresh') {
        try {
            $cachePath = botDir() . '/cache_' . hash('sha256', $pages['Attendance']) . '.json';
            if ($isLiveRefresh || !is_file($cachePath)) sendTypingAction($chat);
            $tables = getTables($pages['Attendance'], $isLiveRefresh, !$isLiveRefresh, TODAY_CACHE_SECONDS, $hash);
            clearAdminExpiredAlert($hash);
            sendSemesterAttendanceReport($tables);
        } catch (Throwable $e) { $handleCmdError($e); }
        return;
    }
    if (in_array($lower, ['gpa', '/gpa', 'cgpa', '/cgpa', 'gpa live', 'cgpa live', 'gpa refresh', 'cgpa refresh', 'overall', '/overall', 'overall gpa', 'overall cgpa', 'percentage', '/percentage', 'result summary', '/result_summary'], true)) {
        try {
            $cachePath = botDir() . '/cache_' . hash('sha256', $pages['Results']) . '.json';
            if ($isLiveRefresh || !is_file($cachePath)) sendTypingAction($chat);
            $tables = getTables($pages['Results'], $isLiveRefresh, !$isLiveRefresh, CACHE_SECONDS, $hash);
            clearAdminExpiredAlert($hash);
            sendResults($tables, true, true);
        } catch (Throwable $e) { $handleCmdError($e); }
        return;
    }
    if (preg_match('/^\/?results?(?:[\s_]+(.+))?$/i', $lower, $rm)) {
        try {
            $argRaw = trim(str_replace('_', ' ', (string)($rm[1] ?? '')));
            $wantDetails = (bool)preg_match('/\b(all|full|details?|detailed|breakdown)\b/i', $argRaw);
            $semFilter = trim((string)preg_replace('/\b(live|fresh|refresh|all|full|details?|detailed|breakdown|overall|summary)\b/i', '', $argRaw));
            $semFilter = stripCmdBrackets($semFilter);
            $cachePath = botDir() . '/cache_' . hash('sha256', $pages['Results']) . '.json';
            if ($isLiveRefresh || !is_file($cachePath)) sendTypingAction($chat);
            // Strictly read results from the real-time ERP dashboard only.
            $tables = getTables($pages['Results'], $isLiveRefresh, !$isLiveRefresh, CACHE_SECONDS, $hash);
            clearAdminExpiredAlert($hash);
            if ($semFilter !== '') {
                sendResults($tables, true, false, $semFilter);
            } elseif ($wantDetails) {
                sendResults($tables, false, false, '');
            } else {
                sendResults($tables, true, true, '');
            }
        } catch (Throwable $e) { $handleCmdError($e); }
        return;
    }
    if (preg_match('/^\/?day[\s_]?order(?:\s+(.*))?$/', $lower, $dm)) {
        $extraArg = trim((string)($dm[1] ?? ''));
        if ($extraArg !== '') {
            if ($isAdm) {
                if (PHP_SAPI !== 'cli' && (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '')) {
                    say('Admin commands are disabled until WEBHOOK_SECRET is set.');
                    return;
                }
                adminCommand($chat, '/admin dayorder ' . $extraArg, '/admin dayorder ' . $extraArg);
                return;
            }
            say("Only the bot administrator can change Day Order. Tap /day_order to view today's Day Order.");
            return;
        }
        $activeRoll = normalizeRoll($activeStudent['roll'] ?? '');
        if (!$isAdm && !isBbaBaRoll($activeRoll)) {
            say('The Day Order feature is available only for II BBA Business Analytics (253301P–253366P).');
            return;
        }
        try {
            sendDayOrderCard(resolveBbaBaDayOrder());
        } catch (Throwable $e) {
            logBotError('day order', $e);
            say('Could not generate today\'s Day Order right now. Please try again shortly.');
        }
        return;
    }
    if (preg_match('/^\/?(time[\s_]?table|tt)$/', $lower)) {
        $activeRoll = normalizeRoll($activeStudent['roll'] ?? '');
        if (!$isAdm && !isBbaBaRoll($activeRoll)) {
            say('The II BBA BA Timetable is available only for roll numbers 253301P–253366P.');
            return;
        }
        try {
            $resolved = resolveBbaBaDayOrder();
            sendTimetableCard(!empty($resolved['configured']) ? (int)$resolved['day_order'] : null, $resolved);
        } catch (Throwable $e) {
            logBotError('timetable', $e);
            say('Could not generate the timetable image right now. Please try again shortly.');
        }
        return;
    }
    if (preg_match('/^\/?(?:set[\s_]+)?target(?:[\s_]+(.*))?$/i', $lower, $tm)) {
        $rawArg = trim(stripCmdBrackets((string)($tm[1] ?? '')));
        $rawArg = trim((string)preg_replace('/\b(live|fresh|refresh)\b/i', '', $rawArg));
        $rawArgClean = trim((string)preg_replace('/\s*%+\s*$/', '', $rawArg));
        $activeRoll = normalizeRoll($activeStudent['roll'] ?? '');
        $ist = new DateTimeZone('Asia/Kolkata');
        $now = new DateTime('now', $ist);
        $todayIso = $now->format('Y-m-d');

        $formatStatusForTarget = function ($targetVal) use ($pages, $hash, $activeRoll, $isLiveRefresh) {
            $tLabel = formatTargetPct($targetVal);
            $overall = null;
            if (!empty($pages['Attendance'])) {
                try {
                    $tables = getTables($pages['Attendance'], $isLiveRefresh, !$isLiveRefresh, CACHE_SECONDS, $hash);
                    $overall = extractOverallAttendance($tables);
                } catch (Throwable $e) {
                    $overall = null;
                }
            }
            if (!$overall) {
                $b = readJson(botDir() . '/below75.json');
                if (isset($b['last_percent'], $b['attended'], $b['held']) && (float)$b['held'] > 0) {
                    $overall = [
                        'attended' => (float)$b['attended'],
                        'held' => (float)$b['held'],
                        'percent' => (float)$b['last_percent'],
                    ];
                }
            }
            if (!$overall || $overall['held'] <= 0) {
                return ['overall' => null, 'below' => false, 'needed' => 0, 'text' => ''];
            }
            $a = $overall['attended'];
            $h = $overall['held'];
            $p = $overall['percent'];
            $needed = classesNeededCount($a, $h, $targetVal);
            if ($p >= $targetVal) {
                return [
                    'overall' => $overall,
                    'below' => false,
                    'needed' => 0,
                    'text' => "\n\nCurrent attendance: " . number_format($p, 1) . "% ($a / $h classes)\nYou are already at or above {$tLabel}%!",
                ];
            }
            if ($targetVal >= 100 && $a < $h) {
                $needed99 = classesNeededCount($a, $h, 99.0);
                $daysPlan99 = consecutiveDaysNeededFromTimetable($needed99, $activeRoll);
                $daysLine99 = '';
                if ($daysPlan99 !== null) {
                    $dayWord = $daysPlan99['days'] === 1 ? 'day' : 'days';
                    $daysLine99 = "\nDays needed for 99% (from today): {$daysPlan99['days']} continuous class $dayWord (Day Order {$daysPlan99['start_day_order']} onwards, {$daysPlan99['total_classes']} classes by {$daysPlan99['end_date_label']})";
                }
                return [
                    'overall' => $overall,
                    'below' => true,
                    'needed' => $needed99,
                    'text' => "\n\nCurrent attendance: " . number_format($p, 1) . "% ($a / $h classes)\n⚠️ 100% is mathematically unreachable after missing a class.\nClosest milestone (99%): Attend the next $needed99 consecutive classes.$daysLine99\n\nYou will receive one daily reminder at 7:00 AM IST.",
                ];
            }
            $daysPlan = consecutiveDaysNeededFromTimetable($needed, $activeRoll);
            $daysLine = '';
            if ($daysPlan !== null) {
                $dayWord = $daysPlan['days'] === 1 ? 'day' : 'days';
                $daysLine = "\nDays needed (from today): {$daysPlan['days']} continuous class $dayWord (Day Order {$daysPlan['start_day_order']} onwards, {$daysPlan['total_classes']} classes by {$daysPlan['end_date_label']})";
            }
            return [
                'overall' => $overall,
                'below' => true,
                'needed' => $needed,
                'text' => "\n\nCurrent attendance: " . number_format($p, 1) . "% ($a / $h classes)\nTo reach {$tLabel}%: Attend the next $needed consecutive classes.$daysLine\n\nYou will receive one daily reminder at 7:00 AM IST until you reach {$tLabel}% or above.",
            ];
        };

        if ($rawArgClean === '') {
            $curTarget = getStudentTarget();
            $curLabel = formatTargetPct($curTarget);
            $statusInfo = $formatStatusForTarget($curTarget);
            $kind = ($curTarget > MIN_PERCENT) ? 'custom target' : 'default minimum';
            sayHtml("🎯 <b>Attendance Target: {$curLabel}%</b> ($kind)" . escHtml($statusInfo['text']) . "\n\nCommands:\n• /target_85 – set target (76–100%)\n• /target_reset – reset to default " . MIN_PERCENT . '%');
            return;
        }
        if (in_array(strtolower($rawArgClean), ['off', 'reset', 'default', 'clear', 'remove'], true)) {
            saveStudentTarget((float)MIN_PERCENT);
            say('✅ Attendance target reset to the default ' . MIN_PERCENT . '%. You will continue receiving alerts only if you drop below ' . MIN_PERCENT . '%.');
            return;
        }
        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $rawArgClean)) {
            sayHtml("Usage:\n• /target_85 – set attendance target (76%–100%)\n• /target – view your current target\n• /target_reset – reset back to " . MIN_PERCENT . '%');
            return;
        }
        $val = round((float)$rawArgClean, 1);
        if ($val < 76 || $val > 100) {
            sayHtml('Please enter a target between <b>76%</b> and <b>100%</b> (e.g. /target_85). Tap /target_reset to return to the default ' . MIN_PERCENT . '% minimum.');
            return;
        }
        $saved = saveStudentTarget($val);
        $savedLabel = formatTargetPct($saved);
        $statusInfo = $formatStatusForTarget($saved);
        if ($saved > MIN_PERCENT && !empty($statusInfo['overall'])) {
            $tFile = studentTargetFile();
            $tState = readJson($tFile);
            $tState['target_percent'] = $saved;
            $tState['is_below'] = (bool)$statusInfo['below'];
            if ($statusInfo['below']) {
                $tState['first_alert_date'] = $todayIso;
                $tState['last_alert_date'] = $todayIso;
                $tState['last_alert_at'] = $now->format('Y-m-d H:i:s');
            }
            writeJson($tFile, $tState);
        }
        $head = ($saved <= MIN_PERCENT)
            ? '✅ Attendance target set to default ' . MIN_PERCENT . '%.'
            : "🎯 Attendance target set to {$savedLabel}%!";
        say($head . $statusInfo['text'] . "\n\nTap /target_reset anytime to return to " . MIN_PERCENT . '%.');
        return;
    }
    if (preg_match('/^\/?(?:(?:dashboard\s+)?monitor(?:ing)?|alerts?|notifications?)(?:[\s\-_]*(on|off|enable|disable|start|stop|pause|resume|mute|unmute|yes|no|1|0))?(?:\s+(.*))?$/i', $lower, $mm)) {
        $compactArg = strtolower(trim((string)($mm[1] ?? '')));
        $trailArg = strtolower(trim(stripCmdBrackets((string)($mm[2] ?? ''))));
        $monArg = $compactArg !== '' ? $compactArg : $trailArg;
        $dir = botDir();
        if ($monArg === '') {
            $globalOn = isGlobalMonitoringEnabled();
            $stuOn = isStudentMonitoringEnabled($dir);
            $statusLine = !$globalOn
                ? 'OFF (paused globally by admin)'
                : ($stuOn ? 'ON' : 'OFF');
            say("🔔 Dashboard Monitoring (Attendance & Results Alerts): $statusLine\n\nCommands:\n• /monitor_off – turn OFF automatic change alerts\n• /monitor_on – turn ON automatic change alerts");
            return;
        }
        if (in_array($monArg, ['off', 'disable', 'stop', 'pause', 'mute', 'no', '0'], true)) {
            setStudentMonitoringEnabled(false, $dir);
            say("⏸ Dashboard monitoring turned OFF.\nYou will no longer receive automatic Attendance or Results change alerts. You can still check reports anytime using /attendance, /today, and /result.\n\nTap /monitor_on anytime to re-enable alerts.");
            return;
        }
        if (in_array($monArg, ['on', 'enable', 'start', 'resume', 'unmute', 'yes', '1'], true)) {
            setStudentMonitoringEnabled(true, $dir);
            $globalNote = isGlobalMonitoringEnabled() ? '' : "\n(Note: Monitoring is currently paused globally by the admin; your preference is saved and will resume once admin turns it back on.)";
            say("✅ Dashboard monitoring turned ON.\nYou will receive automatic alerts whenever your ERP dashboard Attendance or Results change.$globalNote");
            return;
        }
        say("Usage:\n• /monitor – check current monitoring status\n• /monitor_off – turn OFF Attendance & Results alerts\n• /monitor_on – turn ON Attendance & Results alerts");
        return;
    }
    if ($lower === 'mute' || $lower === '/mute' || $lower === 'stop alerts') {
        setStudentMonitoringEnabled(false, botDir());
        say("⏸ Dashboard monitoring turned OFF.\nYou will no longer receive automatic Attendance or Results change alerts.\n\nTap /monitor_on anytime to re-enable alerts.");
        return;
    }
    if ($lower === 'unmute' || $lower === '/unmute' || $lower === 'start alerts') {
        setStudentMonitoringEnabled(true, botDir());
        $globalNote = isGlobalMonitoringEnabled() ? '' : "\n(Note: Monitoring is currently paused globally by the admin; your preference is saved.)";
        say("✅ Dashboard monitoring turned ON for Attendance & Results change alerts.$globalNote");
        return;
    }
    if ($lower === 'hi' || $lower === 'hello') {
        $activeRoll = (string)($activeStudent['roll'] ?? '');
        sayHtml("🎓 <b>Roll No:</b> <code>" . escHtml($activeRoll) . "</code>\nYour student dashboard is ready.");
        sayHtml(welcomeText($activeRoll));
        return;
    }
    $unknownExtra = isBbaBaRoll($activeStudent['roll'] ?? '') ? ', /day_order, /timetable' : '';
    sayHtml("Unknown command. Use /result, /result_sem3, /attendance, /today, /attendance_report, /target, /monitor_on, /monitor_off$unknownExtra, /logout, or /delete.");
}

// ---------- background monitoring ----------
function checkAllStudents() {
    global $CURRENT_CHATS;
    $file = baseDir() . '/monitor.json';
    $started = time();
    $ok = $expired = $failed = $totalChats = $skippedMuted = 0;

    $botState = getBotState();
    if ($botState['mode'] !== 'running' || !isGlobalMonitoringEnabled()) {
        writeJson($file, [
            'started' => $started,
            'finished' => time(),
            'paused' => true,
            'bot_state' => $botState['mode'],
            'ok' => 0,
            'expired' => 0,
            'failed' => 0,
            'skipped_muted' => 0,
            'linked_chats' => 0,
        ]);
        return;
    }

    // Fetch ERP data ONCE per unique student account, then broadcast alerts to every non-admin linked chat.
    foreach (groupedChatUsers() as $hash => $chats) {
        if (!isBotOperational() || !isGlobalMonitoringEnabled()) break;
        $totalChats += count($chats);
        $dir = ensureStudentDir($hash);
        if (!isStudentMonitoringEnabled($dir)) {
            $skippedMuted++;
            continue;
        }
        $s = readJson("$dir/status.json");
        $roll = readJson(userFile($hash))['roll'] ?? '(unknown)';
        try {
            bindBroadcastContext($chats, $hash);
            checkChanges();
            @unlink("$dir/expired_notice");
            clearAdminExpiredAlert($hash);
            $s['last_ok'] = time();
            unset($s['error']);
            $ok++;
        } catch (Throwable $e) {
            logBotError('background monitoring', $e);
            $s['error'] = $e->getMessage();
            if (isExpired($e)) {
                $expired++;
                if (!is_file("$dir/expired_notice")) {
                    say($e->getMessage());
                    touch("$dir/expired_notice");
                }
                notifyAdminExpired($hash, $roll, $e->getMessage());
            } else {
                $failed++;
            }
        } finally {
            $CURRENT_CHATS = null;
        }
        $s['checked_at'] = time();
        writeJson("$dir/status.json", $s);
    }

    writeJson($file, [
        'started' => $started,
        'finished' => time(),
        'paused' => false,
        'ok' => $ok,
        'expired' => $expired,
        'failed' => $failed,
        'skipped_muted' => $skippedMuted,
        'linked_chats' => $totalChats,
    ]);
    heartbeat($failed > 0 && $ok === 0);
}

function heartbeat($allFailed) {
    if (!defined('HEARTBEAT_URL') || !HEARTBEAT_URL) return;
    try { http(HEARTBEAT_URL . ($allFailed ? '/fail' : ''), [CURLOPT_TIMEOUT => 5]); }
    catch (Throwable $e) { logBotError('heartbeat', $e); }
}

// ---------- token-gated JSON Admin API (zero credentials exposed, zero login-history writes) ----------
function adminApiCorsHeaders() {
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    $allowed = false;
    if ($origin !== '') {
        if (defined('ADMIN_ALLOWED_ORIGINS')) {
            $list = is_array(ADMIN_ALLOWED_ORIGINS) ? ADMIN_ALLOWED_ORIGINS : array_map('trim', explode(',', (string)ADMIN_ALLOWED_ORIGINS));
            $allowed = in_array($origin, $list, true);
        } elseif (preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $origin) || preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#i', $origin)) {
            $allowed = true;
        }
    }
    if ($allowed) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Allow-Headers: Authorization, Content-Type');
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
}

function extractBearerToken() {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($auth === '' && function_exists('apache_request_headers')) {
        $hdrs = apache_request_headers();
        foreach ($hdrs as $k => $v) {
            if (strcasecmp($k, 'Authorization') === 0) { $auth = $v; break; }
        }
    }
    if (preg_match('/^\s*Bearer\s+(.+)\s*$/i', (string)$auth, $m)) return trim($m[1]);
    return '';
}

function buildAdminMonitorPayload() {
    $m = readJson(baseDir() . '/monitor.json');
    $failed = failedAccounts();
    $globalOn = isGlobalMonitoringEnabled();
    $studentsMuted = countMutedStudents();
    if (empty($m['finished'])) {
        return [
            'status' => $globalOn ? 'stopped' : 'paused',
            'label' => $globalOn ? 'Stopped' : 'Paused globally',
            'monitoring_enabled' => $globalOn,
            'students_muted' => $studentsMuted,
            'skipped_muted' => 0,
            'started' => null,
            'finished' => null,
            'duration_sec' => 0,
            'age_sec' => null,
            'ok' => 0,
            'failed' => 0,
            'expired' => 0,
            'linked_chats' => 0,
            'failed_accounts' => $failed,
        ];
    }
    $age = max(0, time() - (int)$m['finished']);
    if (!$globalOn) { $status = 'paused'; $label = 'Paused globally'; }
    elseif ($age > 600) { $status = 'stopped'; $label = 'Stopped'; }
    elseif (!empty($m['failed']) && empty($m['ok'])) { $status = 'all_failing'; $label = 'All failing'; }
    elseif (!empty($m['failed'])) { $status = 'degraded'; $label = 'Degraded'; }
    else { $status = 'working'; $label = 'Working'; }
    return [
        'status' => $status,
        'label' => $label,
        'monitoring_enabled' => $globalOn,
        'students_muted' => $studentsMuted,
        'skipped_muted' => (int)($m['skipped_muted'] ?? 0),
        'started' => (int)$m['started'],
        'finished' => (int)$m['finished'],
        'duration_sec' => max(0, (int)$m['finished'] - (int)$m['started']),
        'age_sec' => $age,
        'ok' => (int)($m['ok'] ?? 0),
        'failed' => (int)($m['failed'] ?? 0),
        'expired' => (int)($m['expired'] ?? 0),
        'linked_chats' => (int)($m['linked_chats'] ?? 0),
        'failed_accounts' => $failed,
    ];
}

function formatAdminStudentRow(array $u, $todayIst) {
    $status = 'unchecked';
    if ($u['expired']) $status = 'expired';
    elseif ($u['error'] !== '') $status = 'error';
    elseif ($u['below75']) $status = 'below75';
    elseif (!empty($u['last_ok'])) $status = 'active';
    $daysPlan = $u['below75'] ? consecutiveDaysNeededFromTimetable($u['classes_needed'], $u['roll'] ?? '') : null;
    return [
        'roll' => $u['roll'],
        'username' => $u['username'],
        'name' => $u['name'],
        'device_count' => (int)$u['device_count'],
        'profiles' => $u['profiles'],
        'created_at' => $u['created'],
        'login_at' => $u['login'],
        'last_activity_at' => $u['last'],
        'login_count' => (int)$u['count'],
        'status' => $status,
        'expired' => (bool)$u['expired'],
        'expired_at' => $u['expired_at'],
        'error_reason' => $u['error'] !== '' ? failReason($u['error']) : '',
        'attendance_pct' => $u['attendance_pct'],
        'attended' => $u['attended'],
        'held' => $u['held'],
        'classes_needed' => (int)$u['classes_needed'],
        'days_needed' => $daysPlan ? (int)$daysPlan['days'] : null,
        'days_plan_label' => $daysPlan ? $daysPlan['short_label'] : null,
        'below75' => (bool)$u['below75'],
        'target_percent' => (float)($u['target_percent'] ?? MIN_PERCENT),
        'below_target' => (bool)($u['below_target'] ?? $u['below75']),
        'first_alert_date' => $u['first_alert_date'],
        'last_alert_date' => $u['last_alert_date'],
        'last_alert_at' => $u['last_alert_at'],
        'reminded_today_ist' => ($u['last_alert_date'] ?? '') === $todayIst,
        'monitoring_enabled' => array_key_exists('monitoring_enabled', $u) ? (bool)$u['monitoring_enabled'] : true,
        'checked_at' => $u['checked_at'],
    ];
}

function handleAdminApiRequest() {
    adminApiCorsHeaders();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    $expected = '';
    if (defined('ADMIN_API_TOKEN') && (string)ADMIN_API_TOKEN !== '') $expected = (string)ADMIN_API_TOKEN;
    elseif (defined('WEBHOOK_SECRET') && (string)WEBHOOK_SECRET !== '') $expected = (string)WEBHOOK_SECRET;

    if ($expected === '') {
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => 'Admin API token is not configured in config.php.']);
        exit;
    }
    $provided = extractBearerToken();
    if ($provided === '' || !hash_equals($expected, $provided)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'Unauthorized: invalid or missing Bearer token.']);
        exit;
    }

    if (!is_dir(BOT_DIR)) mkdir(BOT_DIR, 0700, true);
    $action = strtolower(trim((string)($_GET['action'] ?? 'overview')));
    $refresh = ($_GET['refresh'] ?? '') === '1';
    $ist = new DateTimeZone('Asia/Kolkata');
    $now = new DateTime('now', $ist);
    $today = $now->format('Y-m-d');
    $weekStart = (clone $now)->modify('-6 days')->format('Y-m-d');

    try {
        if ($action === 'monitor') {
            echo json_encode(['ok' => true, 'server_time_ist' => $now->format('Y-m-d H:i:s'), 'bot_state' => getBotState(), 'monitor' => buildAdminMonitorPayload()]);
            exit;
        }

        if ($action === 'bot_state') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                $body = json_decode((string)file_get_contents('php://input'), true);
                if (!is_array($body) || !isset($body['mode'])) {
                    http_response_code(400);
                    echo json_encode(['ok' => false, 'error' => 'JSON body must include "mode" ("running", "paused", or "stopped").']);
                    exit;
                }
                $mode = strtolower(trim((string)$body['mode']));
                if (!in_array($mode, ['running', 'paused', 'stopped'], true)) {
                    http_response_code(400);
                    echo json_encode(['ok' => false, 'error' => 'Invalid mode. Allowed: running, paused, stopped.']);
                    exit;
                }
                $durationSec = null;
                if ($mode === 'paused' && isset($body['duration']) && $body['duration'] !== '' && $body['duration'] !== null) {
                    $durationSec = is_numeric($body['duration'])
                        ? max(10, min(30 * 86400, (int)$body['duration']))
                        : parseBotPauseDuration((string)$body['duration']);
                } elseif ($mode === 'paused' && isset($body['duration_minutes']) && is_numeric($body['duration_minutes'])) {
                    $durationSec = max(10, min(30 * 86400, (int)round(((float)$body['duration_minutes']) * 60)));
                }
                $reason = isset($body['reason']) ? (string)$body['reason'] : '';
                $newState = setBotState($mode, $durationSec, $reason, 'admin_api');
                echo json_encode([
                    'ok' => true,
                    'server_time_ist' => $now->format('Y-m-d H:i:s'),
                    'bot_state' => $newState,
                    'monitor' => buildAdminMonitorPayload(),
                ]);
                exit;
            }
            echo json_encode([
                'ok' => true,
                'server_time_ist' => $now->format('Y-m-d H:i:s'),
                'bot_state' => getBotState(),
            ]);
            exit;
        }

        if ($action === 'toggle_monitoring') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                http_response_code(405);
                echo json_encode(['ok' => false, 'error' => 'POST method required.']);
                exit;
            }
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body) || !array_key_exists('enabled', $body)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'JSON body must include boolean "enabled".']);
                exit;
            }
            $enabled = (bool)$body['enabled'];
            $rollArg = trim((string)($body['roll'] ?? ''));
            if ($rollArg !== '') {
                $normRoll = normalizeRoll($rollArg);
                $targetHash = accountHash($normRoll);
                if (!is_file(userFile($targetHash))) {
                    $foundHash = null;
                    foreach (glob(baseDir() . '/users/*.json') ?: [] as $uf) {
                        $uData = readJson($uf);
                        if (normalizeRoll($uData['roll'] ?? '') === $normRoll) {
                            $foundHash = basename($uf, '.json');
                            break;
                        }
                    }
                    $targetHash = $foundHash;
                }
                if (!$targetHash || !is_file(userFile($targetHash))) {
                    http_response_code(404);
                    echo json_encode(['ok' => false, 'error' => "No registered student found for roll $normRoll."]);
                    exit;
                }
                setStudentMonitoringEnabled($enabled, ensureStudentDir($targetHash));
                echo json_encode([
                    'ok' => true,
                    'scope' => 'student',
                    'roll' => $normRoll,
                    'monitoring_enabled' => $enabled,
                    'server_time_ist' => $now->format('Y-m-d H:i:s'),
                    'monitor' => buildAdminMonitorPayload(),
                ]);
                exit;
            }
            setGlobalMonitoringEnabled($enabled);
            echo json_encode([
                'ok' => true,
                'scope' => 'global',
                'monitoring_enabled' => $enabled,
                'server_time_ist' => $now->format('Y-m-d H:i:s'),
                'monitor' => buildAdminMonitorPayload(),
            ]);
            exit;
        }

        if ($action === 'day_order') {
            echo json_encode(array_merge(['ok' => true, 'server_time_ist' => $now->format('Y-m-d H:i:s')], buildDayOrderAdminPayload()));
            exit;
        }

        if ($action === 'day_order_update') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                http_response_code(405);
                echo json_encode(['ok' => false, 'error' => 'POST method required.']);
                exit;
            }
            $body = json_decode((string)file_get_contents('php://input'), true);
            if (!is_array($body)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Invalid JSON request body.']);
                exit;
            }
            try {
                $res = applyDayOrderMutation($body);
            } catch (Throwable $e) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
                exit;
            }
            echo json_encode(array_merge(
                ['ok' => true, 'message' => $res['message'], 'server_time_ist' => $now->format('Y-m-d H:i:s')],
                buildDayOrderAdminPayload()
            ));
            exit;
        }

        if ($action === 'analyze_results') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                http_response_code(405);
                echo json_encode(['ok' => false, 'error' => 'POST method required.']);
                exit;
            }
            $body = json_decode((string)file_get_contents('php://input'), true);
            $semArg = is_array($body) ? trim((string)($body['sem'] ?? '')) : trim((string)($_GET['sem'] ?? ''));
            $modeArg = 'cache';
            $startArg = is_array($body) ? trim((string)($body['start_roll'] ?? DEFAULT_CLASS_ROLL_START)) : DEFAULT_CLASS_ROLL_START;
            $endArg = is_array($body) ? trim((string)($body['end_roll'] ?? DEFAULT_CLASS_ROLL_END)) : DEFAULT_CLASS_ROLL_END;
            $refreshArg = (is_array($body) && !empty($body['refresh'])) || !empty($_GET['refresh']) ? 'refresh' : '';
            $argLine = trim("$semArg $modeArg $refreshArg $startArg $endArg");
            try {
                $report = adminAnalyzeClassResults(null, $argLine, false);
            } catch (InvalidArgumentException $e) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
                exit;
            }
            echo json_encode(array_merge(['server_time_ist' => $now->format('Y-m-d H:i:s')], $report));
            exit;
        }

        if ($action === 'send_results') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                http_response_code(405);
                echo json_encode(['ok' => false, 'error' => 'POST method required.']);
                exit;
            }
            $body = json_decode((string)file_get_contents('php://input'), true);
            $semArg = is_array($body) ? trim((string)($body['sem'] ?? '')) : trim((string)($_GET['sem'] ?? ''));
            $report = adminSendResultsBroadcast(null, $semArg, false);
            echo json_encode(array_merge(['server_time_ist' => $now->format('Y-m-d H:i:s')], $report));
            exit;
        }

        if ($action === 'delete_user') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                http_response_code(405);
                echo json_encode(['ok' => false, 'error' => 'POST method required.']);
                exit;
            }
            $body = json_decode((string)file_get_contents('php://input'), true);
            $rollArg = is_array($body) ? trim((string)($body['roll'] ?? '')) : trim((string)($_GET['roll'] ?? ''));
            $res = adminDeleteAccountByRoll($rollArg);
            $status = (int)($res['status'] ?? 200);
            unset($res['status']);
            http_response_code($status);
            echo json_encode(array_merge(['server_time_ist' => $now->format('Y-m-d H:i:s')], $res));
            exit;
        }

        if ($action === 'send_message') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                http_response_code(405);
                echo json_encode(['ok' => false, 'error' => 'POST method required.']);
                exit;
            }
            $body = json_decode((string)file_get_contents('php://input'), true);
            $rollArg = is_array($body) ? trim((string)($body['roll'] ?? '')) : '';
            $msgArg = is_array($body) ? (string)($body['message'] ?? '') : '';
            $res = ($rollArg === '' || strtolower($rollArg) === 'all')
                ? adminBroadcastMessage($msgArg)
                : adminSendMessageToRoll($rollArg, $msgArg);
            $status = (int)($res['status'] ?? 200);
            unset($res['status']);
            http_response_code($status);
            echo json_encode(array_merge(['server_time_ist' => $now->format('Y-m-d H:i:s')], $res));
            exit;
        }

        if ($action === 'broadcast_message') {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
                http_response_code(405);
                echo json_encode(['ok' => false, 'error' => 'POST method required.']);
                exit;
            }
            $body = json_decode((string)file_get_contents('php://input'), true);
            $msgArg = is_array($body) ? (string)($body['message'] ?? '') : '';
            $res = adminBroadcastMessage($msgArg);
            $status = (int)($res['status'] ?? 200);
            unset($res['status']);
            http_response_code($status);
            echo json_encode(array_merge(['server_time_ist' => $now->format('Y-m-d H:i:s')], $res));
            exit;
        }

        if ($action === 'students') {
            $users = adminUsers($refresh);
            $rows = array_map(function ($u) use ($today) { return formatAdminStudentRow($u, $today); }, $users);
            echo json_encode(['ok' => true, 'server_time_ist' => $now->format('Y-m-d H:i:s'), 'students' => $rows]);
            exit;
        }

        if ($action === 'below75') {
            $users = adminUsers($refresh);
            $list = [];
            foreach ($users as $u) {
                if (!$u['below75']) continue;
                $list[] = formatAdminStudentRow($u, $today);
            }
            usort($list, function ($a, $b) { return ($a['attendance_pct'] ?? 0) <=> ($b['attendance_pct'] ?? 0); });
            echo json_encode(['ok' => true, 'server_time_ist' => $now->format('Y-m-d H:i:s'), 'students' => $list]);
            exit;
        }

        if ($action === 'expired') {
            $users = adminUsers($refresh);
            $meta = readJson(adminMetaFile());
            $alerted = is_array($meta['expired_alerted'] ?? null) ? $meta['expired_alerted'] : [];
            $list = [];
            foreach ($users as $u) {
                if (!$u['expired']) continue;
                $row = formatAdminStudentRow($u, $today);
                $al = $alerted[$u['hash']] ?? [];
                $row['alerted_at_ist'] = $al['alerted_at_ist'] ?? null;
                $row['alert_reason'] = $al['reason'] ?? ($u['error'] !== '' ? failReason($u['error']) : 'Session expired');
                $row['alert_delivered'] = !empty($al['delivered']);
                $list[] = $row;
            }
            echo json_encode(['ok' => true, 'server_time_ist' => $now->format('Y-m-d H:i:s'), 'students' => $list]);
            exit;
        }

        if ($action === 'student') {
            $roll = normalizeRoll($_GET['roll'] ?? '');
            if ($roll === '') {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Roll number is required.']);
                exit;
            }
            $users = adminUsers(false);
            $match = null;
            foreach ($users as $u) {
                if (strcasecmp($u['roll'], $roll) === 0) { $match = $u; break; }
            }
            if (!$match) {
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Student not found.']);
                exit;
            }
            $hash = $match['hash'];
            $dir = studentDir($hash);
            $snap = readJson("$dir/snapshot.json");
            $attTables = is_array($snap['Attendance'] ?? null) ? $snap['Attendance'] : [];
            $resTables = is_array($snap['Results'] ?? null) ? $snap['Results'] : [];
            if ($refresh) {
                try {
                    bindContext('__admin_api__', $hash);
                    $pages = botPages();
                    if (!empty($pages['Attendance'])) $attTables = getTables($pages['Attendance'], true);
                    if (!empty($pages['Results'])) $resTables = getTables($pages['Results'], true);
                } catch (Throwable $e) {
                    logBotError('admin_api stealth fetch', $e);
                }
            }

            $overall = $attTables ? extractOverallAttendance($attTables) : null;
            $subjects = [];
            foreach ($attTables as $t) {
                if (!isAttendance($t)) continue;
                foreach ($t['rows'] as $r) {
                    if (isTotal($r)) continue;
                    $st = stats($t, $r);
                    $subjects[] = [
                        'name' => $st['name'],
                        'held' => $st['h'],
                        'attended' => $st['a'],
                        'absent' => $st['ab'],
                        'percent' => round($st['p'], 1),
                        'status' => status($st['a'], $st['h']),
                    ];
                }
                break;
            }

            $todayData = $attTables ? extractTodayPeriodData($attTables) : ['has_entries' => false, 'date_iso' => $today, 'date_label' => date('d M Y', strtotime($today)), 'tags' => [], 'found_date_column' => false];

            $histRaw = readJson("$dir/history.json");
            ksort($histRaw);
            $history = [];
            foreach (array_slice($histRaw, -30, 30, true) as $date => $pair) {
                $a = (float)($pair[0] ?? 0);
                $h = (float)($pair[1] ?? 0);
                $history[] = [
                    'date' => $date,
                    'attended' => $a,
                    'held' => $h,
                    'percent' => $h > 0 ? round($a * 100 / $h, 1) : 0.0,
                ];
            }
            $history = array_reverse($history);

            $semesterLog = ['cols' => [], 'rows' => []];
            foreach ($attTables as $t) {
                $dateCol = find($t['cols'], '/^\s*(date|attendance date|day)\s*$/i');
                if ($dateCol === null) continue;
                $periodCols = [];
                foreach ($t['cols'] as $i => $head) {
                    if (preg_match('/^\s*(?:p|period|hr|hour|h)\s*\d+\s*$/i', $head)) $periodCols[] = $i;
                }
                if (!$periodCols) continue;
                $cols = ['Date'];
                foreach ($periodCols as $i) $cols[] = normalizePeriodLabel($t['cols'][$i]);
                $rows = [];
                foreach ($t['rows'] as $r) {
                    if (isTotal($r)) continue;
                    $d = trim((string)($r[$dateCol] ?? ''));
                    if ($d === '') continue;
                    $row = [$d];
                    foreach ($periodCols as $i) {
                        $st = normalizePeriodStatus($r[$i] ?? '');
                        $row[] = $st !== null ? $st : '-';
                    }
                    $rows[] = $row;
                    if (count($rows) >= 30) break;
                }
                $semesterLog = ['cols' => $cols, 'rows' => $rows];
                break;
            }

            $results = [];
            $resultSummaries = [];
            foreach ($resTables ? semesters($resTables) : [] as $sem) {
                $results[] = ['label' => $sem['label'], 'cols' => $sem['cols'], 'rows' => $sem['rows']];
                $sum = computeResultSummary($sem['cols'], $sem['rows'], $sem['label'], (string)($sem['meta_text'] ?? ''), true);
                if ($sum !== null) $resultSummaries[] = $sum;
            }

            echo json_encode([
                'ok' => true,
                'server_time_ist' => $now->format('Y-m-d H:i:s'),
                'student' => formatAdminStudentRow($match, $today),
                'overall' => $overall,
                'subjects' => $subjects,
                'today' => [
                    'date_iso' => $todayData['date_iso'],
                    'date_label' => $todayData['date_label'],
                    'has_entries' => (bool)$todayData['has_entries'],
                    'found_date_column' => (bool)$todayData['found_date_column'],
                    'tags' => $todayData['tags'],
                ],
                'history' => $history,
                'semester_log' => $semesterLog,
                'results' => $results,
                'result_summaries' => $resultSummaries,
            ]);
            exit;
        }

        // Default: overview
        $users = adminUsers($refresh);
        $activeToday = $activeWeek = $newToday = $expiredCount = $below75Count = $errorCount = $totalChats = 0;
        $rows = [];
        foreach ($users as $u) {
            $totalChats += (int)$u['device_count'];
            $last = adminToIst($u['last']);
            if ($last) {
                if ($last->format('Y-m-d') === $today) $activeToday++;
                if ($last->format('Y-m-d') >= $weekStart) $activeWeek++;
            }
            $created = adminToIst($u['created']);
            if ($created && $created->format('Y-m-d') === $today) $newToday++;
            if ($u['expired']) $expiredCount++;
            if ($u['below75']) $below75Count++;
            if ($u['error'] !== '' && !$u['expired']) $errorCount++;
            $rows[] = formatAdminStudentRow($u, $today);
        }
        $attention = array_values(array_filter($rows, function ($r) { return $r['below75']; }));
        usort($attention, function ($a, $b) { return ($a['attendance_pct'] ?? 0) <=> ($b['attendance_pct'] ?? 0); });
        $recentExpired = array_values(array_filter($rows, function ($r) { return $r['expired']; }));

        echo json_encode([
            'ok' => true,
            'server_time_ist' => $now->format('Y-m-d H:i:s'),
            'kpis' => [
                'total_students' => count($users),
                'linked_chats' => $totalChats,
                'active_today' => $activeToday,
                'active_week' => $activeWeek,
                'new_today' => $newToday,
                'below75' => $below75Count,
                'expired' => $expiredCount,
                'errors' => $errorCount,
            ],
            'bot_state' => getBotState(),
            'monitor' => buildAdminMonitorPayload(),
            'attention' => array_slice($attention, 0, 10),
            'recent_expired' => array_slice($recentExpired, 0, 10),
        ]);
        exit;
    } catch (Throwable $e) {
        logBotError('admin_api', $e);
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Failed to load admin data from server.']);
        exit;
    }
}

// HTTP entry points: token-gated Admin JSON API or Telegram HTTPS webhook.
if (PHP_SAPI !== 'cli') {
    if (isset($_GET['admin_api']) && $_GET['admin_api'] === '1') {
        handleAdminApiRequest();
    }
    if (defined('WEBHOOK_SECRET') && WEBHOOK_SECRET !== '' &&
        !hash_equals((string)WEBHOOK_SECRET, (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
        http_response_code(403);
        exit('Forbidden');
    }
    $update = json_decode((string)file_get_contents('php://input'), true);
    // ACK Telegram immediately so slow ERP fetches or retries never stall subsequent commands.
    flushWebhookResponse();
    if (is_array($update)) {
        $chat = $update['message']['chat']['id'] ?? null;
        $message = trim($update['message']['text'] ?? '');
        if ($chat !== null && $message !== '') {
            if (!is_dir(BOT_DIR)) mkdir(BOT_DIR, 0700, true);
            foreach ([baseDir() . '/users', baseDir() . '/student_data'] as $dir) if (!is_dir($dir)) mkdir($dir, 0700, true);
            processCommand($chat, $message, $update['message']['from'] ?? []);
            // Refresh any stale or newly-registered ERP caches in parallel AFTER replying to the user.
            runDeferredCacheRefreshes();
        }
    }
    exit;
}

// In webhook mode, CLI cron is used only for background change monitoring, not getUpdates polling.
if (PHP_SAPI === 'cli' && defined('USE_WEBHOOK') && USE_WEBHOOK) {
    if (!is_dir(BOT_DIR)) mkdir(BOT_DIR, 0700, true);
    $lock = fopen(BOT_DIR . '/monitor.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit;
    $stamp = BOT_DIR . '/last_multi_check';
    if (time() - (int)@file_get_contents($stamp) >= 290) {
        file_put_contents($stamp, time());
        checkAllStudents();
    }
    exit;
}

// ---------- main ----------
if (!defined('TELEGRAM_TOKEN') || !defined('TELEGRAM_CHAT_ID') || !defined('COOKIE') || !defined('PAGES')) {
    exit("config.php must define TELEGRAM_TOKEN, TELEGRAM_CHAT_ID, COOKIE and PAGES.\n");
}
if (!is_dir(BOT_DIR)) mkdir(BOT_DIR, 0700, true);
foreach ([baseDir() . '/users', baseDir() . '/student_data'] as $dir) if (!is_dir($dir)) mkdir($dir, 0700, true);
$lock = fopen(BOT_DIR . '/bot.lock', 'c');
if (!$lock) exit("Cannot write to " . BOT_DIR . "\n");
if (!flock($lock, LOCK_EX | LOCK_NB)) exit;
$end = time() + 55;
try {
    $offsetFile = BOT_DIR . '/bot_offset'; $offset = (int)@file_get_contents($offsetFile);
    while (($left = $end - time()) > 1) {
        $wait = min(20, $left);
        // cURL must wait longer than Telegram's long poll
        $updates = tg('getUpdates', ['offset' => $offset, 'timeout' => $wait, 'allowed_updates' => json_encode(['message'])], false, $wait + 10);
        foreach ($updates['result'] ?? [] as $u) {
            $offset = $u['update_id'] + 1; file_put_contents($offsetFile, $offset);
            $chat = $u['message']['chat']['id'] ?? null;
            $message = trim($u['message']['text'] ?? '');
            if ($chat === null || $message === '') continue;
            processCommand($chat, $message, $u['message']['from'] ?? []);
        }
    }
    // Release bot.lock BEFORE deferred cache refreshes and background monitoring so incoming commands are never blocked.
    flock($lock, LOCK_UN);
    fclose($lock);
    $lock = null;

    // Refresh any stale or newly-registered caches only AFTER releasing bot.lock and replying to all queued messages.
    runDeferredCacheRefreshes();

    $stamp = BOT_DIR . '/last_multi_check';
    if (time() - (int)@file_get_contents($stamp) >= 290) {
        $monLock = fopen(BOT_DIR . '/monitor.lock', 'c');
        if ($monLock && flock($monLock, LOCK_EX | LOCK_NB)) {
            file_put_contents($stamp, time());
            checkAllStudents();
            flock($monLock, LOCK_UN);
            fclose($monLock);
        } elseif ($monLock) {
            fclose($monLock);
        }
    }
} catch (Exception $e) {
    echo date('c'), ' ', $e->getMessage(), "\n";
} finally {
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
while (true) {

    // Existing ERP monitoring logic

    sleep(300);

}