<?php

declare(strict_types=1);

require __DIR__ . '/calendar.php';
require __DIR__ . '/repository.php';
require __DIR__ . '/pages.php';

const ROOT_DIR = __DIR__ . '/..';
/** Same as PRAGMA user_version in db/schema.sql. */
const SCHEMA_VERSION = 5;
const SESSION_LIFETIME = 180 * 86400;
const MAX_TEXT_LENGTH = 100;
const MEAL_TIMES = ['lunch' => 'Mittagessen', 'dinner' => 'Abendessen'];
/** For slot names like "Dienstag Mittag" (slot_name()). */
const MEAL_TIMES_SHORT = ['lunch' => 'Mittag', 'dinner' => 'Abend'];

// Same values as the CHECK constraints in db/schema.sql. Meaning: docs/requirements.md#meal-tags.
const MEAL_TAGS = [
    'protein_source' => ['label' => 'Proteinquelle', 'values' => [
        'meat' => 'Fleisch', 'poultry' => 'Geflügel', 'fish' => 'Fisch', 'legumes' => 'Hülsenfrüchte',
        'egg' => 'Ei', 'dairy_cheese' => 'Milchprodukte/Käse', 'tofu_meat_substitute' => 'Tofu & Fleischersatz',
        'none' => 'Keine Proteinquelle',
    ]],
    'heaviness' => ['label' => 'Bekömmlichkeit', 'values' => [
        'light' => 'Leicht', 'medium' => 'Mittel', 'heavy' => 'Schwer',
    ]],
    'prep_time' => ['label' => 'Zubereitungszeit', 'values' => [
        'quick' => 'Schnell (≤ 20 Min.)', 'medium' => 'Mittel (20–40 Min.)', 'slow' => 'Lang (> 40 Min.)',
    ]],
    'child_factor' => ['label' => 'Kindertauglichkeit', 'values' => [
        'high_flyer' => 'Alle mögen es', 'deconstructed' => 'Baukasten (einzeln servierbar)',
        'acquired_taste' => 'Gewöhnungsbedürftig',
    ]],
    'shelf_life' => ['label' => 'Haltbarkeit', 'hint' => 'der ungekochten Zutaten', 'values' => [
        'short' => 'Kurz (1–2 Tage)', 'medium' => 'Mittel (3–5 Tage)', 'long' => 'Lang (> 5 Tage)',
    ]],
    'leftovers' => ['label' => 'Reste', 'hint' => 'des gekochten Gerichts am Folgetag', 'values' => [
        'reheats_well' => 'Gut aufwärmbar', 'eat_fresh' => 'Frisch essen',
    ]],
    'vegetable_level' => ['label' => 'Gemüse', 'values' => [
        'main_component' => 'Genug enthalten', 'side_dish' => 'Gemüsebeilage kochen', 'raw_veggies_needed' => 'Rohkost dazu',
    ]],
];

/** Ingredient categories in the order of the grocery list (FR-28). Same values as the CHECK in db/schema.sql. */
const INGREDIENT_CATEGORIES = [
    'fruit_vegetables' => 'Früchte & Gemüse',
    'meat_fish' => 'Fleisch & Fisch',
    'dairy_eggs_ready_meals' => 'Milchprodukte, Eier & frische Fertiggerichte',
    'bread_pastries' => 'Brot & Backwaren',
    'pasta_condiments_canned' => 'Pasta, Würzmittel & Konserven',
    'snacks_sweets' => 'Snacks & Süssigkeiten',
    'frozen' => 'Tiefkühlprodukte',
    'drinks_coffee_tea' => 'Getränke, Kaffee & Tee',
    'wine_beer_spirits' => 'Wein, Bier & Spirituosen',
    'other' => 'Sonstige',
];

const MAX_URL_LENGTH = 2000;

/** Yes/no columns of a meal (FR-34, FR-38): UI label. */
const MEAL_FLAGS = ['advance_prep' => 'Vorarbeit nötig', 'oily_fish' => 'Fettreicher Fisch'];

/** Tags shown in the day view and the meal list (docs/decisions.md D-25). */
const SUMMARY_TAGS = ['protein_source', 'prep_time', 'child_factor'];

/** Hint kinds (slot_hints()) per view: for cooking (day), looking ahead (week), deciding (planning, week blueprint editor). FR-14. */
const VIEW_HINTS = [
    // Without "slow": the prep time tag already says it.
    'day' => ['leftovers', 'prepared', 'reuse_old', 'cook_double', 'advance_prep', 'side_dish', 'raw_veggies_needed', 'familiar_side'],
    'week' => ['leftovers', 'prepared', 'reuse_old', 'cook_double', 'advance_prep', 'slow'],
    'planning' => ['leftovers', 'prepared', 'reuse_old', 'cook_double', 'advance_prep', 'slow', 'acquired_taste_twice',
        'heavy_dinner', 'not_fresh_short', 'not_fresh_medium'],
];

/** A slot chosen to re-use takes the same meal from at most this many days before (FR-39). */
const REUSE_DAYS = 7;

/**
 * Health balance (FR-35): rule => slots per week with all values of "where" (tag or MEAL_FLAGS column => value), min and
 * max (null: none), and the reason shown if not met (FR-36). Optional: "label" (default: of the first value).
 */
const BALANCE_RULES = [
    'meat' => ['where' => ['protein_source' => 'meat'], 'min' => 0, 'max' => 1,
        'reason' => 'Viel rotes und verarbeitetes Fleisch erhöht das Risiko für Darmkrebs und Herz-Kreislauf-Krankheiten.'],
    'poultry' => ['where' => ['protein_source' => 'poultry'], 'min' => 1, 'max' => 2,
        'reason' => 'Liefert Eiweiss und Eisen für die Kinder. Mit Fleisch zusammen höchstens 3× pro Woche.'],
    'oily_fish' => ['where' => ['oily_fish' => 1], 'min' => 1, 'max' => 2,
        'reason' => 'Liefert Omega-3 (DHA) für Gehirn und Augen, auch fürs Baby über die Muttermilch. Höchstens 2× wegen Schadstoffen.'],
    'lean_fish' => ['where' => ['protein_source' => 'fish', 'oily_fish' => 0], 'min' => 0, 'max' => 1,
        'label' => 'Magerer Fisch', 'reason' => 'Hat kaum Omega-3, fettreicher Fisch ist die bessere Wahl.'],
    'legumes' => ['where' => ['protein_source' => 'legumes'], 'min' => 2, 'max' => null,
        'reason' => 'Liefern Eiweiss, Ballaststoffe und Eisen, ein guter Ersatz für Fleisch.'],
    'heavy_cheese' => ['where' => ['protein_source' => 'dairy_cheese', 'heaviness' => 'heavy'], 'min' => 0, 'max' => 3,
        'label' => 'Schwere Käsegerichte', 'reason' => 'Viel Salz und gesättigte Fette.'],
    'acquired_taste' => ['where' => ['child_factor' => 'acquired_taste'], 'min' => 0, 'max' => 2,
        'reason' => 'Kinder lernen Neues durch Wiederholung, zu viel auf einmal frustriert sie.'],
];

/** Filters of the meal list in "Anderes Gericht" (FR-17). */
const FILTER_TAGS = ['prep_time', 'protein_source'];

const WEEK_PLANNED = 'Die Planung der Woche ist abgeschlossen. Ändern geht jetzt in der Tagesansicht.';

/** Invalid user input; the message is shown in the UI. */
final class UserError extends RuntimeException
{
}

function load_config(string $file): array
{
    if (!is_file($file)) {
        throw new RuntimeException("Config file not found: $file");
    }
    $config = require $file;
    if (!is_string($config['password_hash'] ?? null) || $config['password_hash'] === ''
        || !is_string($config['data_dir'] ?? null)) {
        throw new RuntimeException('Invalid config, see config.example.php');
    }
    return $config;
}

function open_db(string $dataDir): PDO
{
    if (!is_dir($dataDir)) {
        mkdir($dataDir, 0700, true);
    }
    $file = $dataDir . '/db.sqlite';
    $db = new PDO('sqlite:' . $file, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    if (schema_version($db) < SCHEMA_VERSION) {
        in_transaction($db, function () use ($db, $file, $dataDir): void {
            $version = schema_version($db);
            if ($version === 0) {
                $db->exec(file_get_contents(ROOT_DIR . '/db/schema.sql'));
            } elseif ($version < SCHEMA_VERSION) {
                // See docs/architecture.md#data-model (migrations).
                backup_db($file, $dataDir . '/backups/before-v' . SCHEMA_VERSION . '.sqlite');
                for ($version++; $version <= SCHEMA_VERSION; $version++) {
                    $db->exec(file_get_contents(ROOT_DIR . "/db/migrations/$version.sql"));
                }
            }
        });
    }
    $version = schema_version($db);
    if ($version !== SCHEMA_VERSION) {
        throw new RuntimeException("Database schema version $version, expected " . SCHEMA_VERSION);
    }
    return $db;
}

function schema_version(PDO $db): int
{
    return (int)$db->query('PRAGMA user_version')->fetchColumn();
}

/** Consistent copy of the database, also while another connection writes (docs/decisions.md D-52). */
function backup_db(string $source, string $target): void
{
    if (!is_dir(dirname($target))) {
        mkdir(dirname($target), 0700, true);
    }
    $db = new SQLite3($source, SQLITE3_OPEN_READONLY);
    $db->enableExceptions(true);
    $db->busyTimeout(10000);
    $copy = new SQLite3("$target.tmp");
    $copy->enableExceptions(true);
    $db->backup($copy);
    $copy->close();
    $db->close();
    rename("$target.tmp", $target);
}

function start_session(string $dataDir): void
{
    $dir = $dataDir . '/sessions';
    if (!is_dir($dir)) {
        mkdir($dir, 0700, true);
    }
    ini_set('session.save_path', $dir);
    ini_set('session.gc_maxlifetime', (string)SESSION_LIFETIME);
    ini_set('session.gc_probability', '1');
    ini_set('session.gc_divisor', '100');
    ini_set('session.use_strict_mode', '1');
    session_name('menuplan');
    session_set_cookie_params(['lifetime' => SESSION_LIFETIME] + cookie_options());
    session_start();
    // PHP only sends the cookie for new sessions; renew it so it lasts 180 days after the last use.
    if (($_COOKIE[session_name()] ?? null) === session_id()) {
        setcookie(session_name(), session_id(), ['expires' => time() + SESSION_LIFETIME] + cookie_options());
    }
}

function cookie_options(): array
{
    // The PHP dev server runs on http://localhost, see README.md.
    return ['path' => '/', 'secure' => PHP_SAPI !== 'cli-server', 'httponly' => true, 'samesite' => 'Lax'];
}

function logged_in(): bool
{
    return ($_SESSION['authenticated'] ?? false) === true;
}

function csrf_token(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function csrf_valid(): bool
{
    $token = $_POST['csrf'] ?? null;
    return is_string($token) && is_string($_SESSION['csrf'] ?? null) && hash_equals($_SESSION['csrf'], $token);
}

/** $target: id of the element the message belongs to; null shows it at the top of the page. */
function set_flash(string $text, bool $error, ?string $target = null): void
{
    $_SESSION['flash'] = ['text' => $text, 'error' => $error, 'target' => $target];
}

function take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $flash;
}

/** Collapses whitespace and control characters, trims, and checks the length. */
function clean_text(mixed $value): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new UserError('Ungültige Eingabe.');
    }
    $text = trim(preg_replace('/[\s\p{Cc}]+/u', ' ', $value));
    if (mb_strlen($text) > MAX_TEXT_LENGTH) {
        throw new UserError('Höchstens ' . MAX_TEXT_LENGTH . ' Zeichen erlaubt.');
    }
    return $text;
}

function e(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect(string $location): never
{
    header('Location: ' . $location, true, 303);
    exit;
}

/** $nav: active menu item ('day', 'week', 'planning', 'meals'), '' for none; null hides the menu. */
function render(string $template, string $title, array $vars = [], ?string $nav = null, int $status = 200): never
{
    http_response_code($status);
    $flash = session_status() === PHP_SESSION_ACTIVE ? take_flash() : null;
    extract($vars, EXTR_SKIP);
    ob_start();
    require ROOT_DIR . "/templates/$template.php";
    $content = ob_get_clean();
    require ROOT_DIR . '/templates/layout.php';
    exit;
}

function render_error(int $status, string $message): never
{
    render('error', 'Fehler', ['message' => $message], null, $status);
}

/** URL of a file in public/ that changes when the file changes, so browsers never use an outdated copy. */
function asset_url(string $path): string
{
    return $path . '?v=' . filemtime(ROOT_DIR . '/public' . $path);
}

/**
 * HTML for a slot in $view (a key of VIEW_HINTS), without hints once past. $entries: see load_entries(), including
 * 2 × REUSE_DAYS before and REUSE_DAYS after, so that a re-use of a re-use is found (reuse_from()).
 * The day view adds the protein avatar and SUMMARY_TAGS (without the prep time for a re-use, FR-39), the planning
 * view the protein source (docs/decisions.md D-25).
 */
function slot_html(array $entries, DateTimeImmutable $date, string $mealTime, string $view): string
{
    $entry = $entries[$date->format('Y-m-d')][$mealTime];
    if ($entry['meal'] === null) {
        return match (true) {
            $entry['note'] !== null => '<em class="note">' . e($entry['note']) . '</em>',
            $entry['moved_away'] => '<em class="moved">Verschoben'
                . ($entry['moved_to'] === null ? '' : ' auf ' . e(slot_name(...$entry['moved_to']))) . '</em>',
            $entry['changed'] => '<em class="skipped">Ausgelassen</em>',
            default => '<span class="unplanned">Nicht geplant</span>',
        };
    }
    $name = '<p class="meal-name">' . e($entry['meal']) . ($entry['changed']
        ? ' <small class="swapped">' . ($entry['moved'] ? 'verschoben' : 'getauscht') . '</small>' : '') . '</p>';
    $hints = is_past($date, $mealTime) ? '' : hints_html($entries, $date, $mealTime, $view);
    return match ($view) {
        'day' => '<div class="meal">' . avatar_html($entry['protein_source']) . '<div>' . $name
            . tags_html($entry, reuse_from($entries, $date, $mealTime) === null ? SUMMARY_TAGS
                : array_values(array_diff(SUMMARY_TAGS, ['prep_time'])), false) . '</div>' . $hints . '</div>',
        'planning' => $name . tags_html($entry, ['protein_source']) . $hints,
        default => $name . $hints,
    };
}

/** Hints of a slot with a meal that $view shows (VIEW_HINTS). $entries: see slot_html(). */
function hints_html(array $entries, DateTimeImmutable $date, string $mealTime, string $view): string
{
    $hints = '';
    foreach (array_intersect_key(slot_hints($entries, $date, $mealTime), array_flip(VIEW_HINTS[$view])) as $kind => $label) {
        $hints .= '<li class="hint-' . e($kind) . '">' . e($label) . '</li>';
    }
    return $hints === '' ? '' : '<ul class="hints" aria-label="Hinweise">' . $hints . '</ul>';
}

/**
 * Values of $tags with their icons, after the protein source oily fish if set, and after the prep time advance
 * preparation if set and $withAdvancePrep (the day view shows it as a hint) (MEAL_FLAGS). $meal: row with these columns. Spans, as buttons allow no lists.
 */
function tags_html(array $meal, array $tags = SUMMARY_TAGS, bool $withAdvancePrep = true): string
{
    $items = '';
    foreach ($tags as $tag) {
        $items .= '<span role="listitem" class="' . e(tag_class($tag, $meal[$tag])) . '"><span class="visually-hidden">'
            . e(MEAL_TAGS[$tag]['label']) . ': </span>' . e(MEAL_TAGS[$tag]['values'][$meal[$tag]]) . '</span>';
        $flag = match ($tag) {
            'protein_source' => 'oily_fish',
            'prep_time' => $withAdvancePrep ? 'advance_prep' : null,
            default => null,
        };
        if ($flag !== null && $meal[$flag] === 1) {
            $items .= '<span role="listitem" class="tag-' . $flag . '">' . e(MEAL_FLAGS[$flag]) . '</span>';
        }
    }
    return '<span class="tags" role="list" aria-label="Eigenschaften">' . $items . '</span>';
}

/** Icon of a tag value, or of a MEAL_FLAGS column $value if $tag is null. */
function avatar_html(string $value, ?string $tag = 'protein_source'): string
{
    return '<span class="avatar ' . e($tag === null ? "tag-$value" : tag_class($tag, $value)) . '" aria-hidden="true"></span>';
}

/** CSS class that shows the icon of a tag value (public/assets/app.css). */
function tag_class(string $tag, string $value): string
{
    return "tag-$tag-$value";
}

/** @return array<string, string> kind => label, see docs/requirements.md#meal-tags (FR-14). $entries: see slot_html(). */
function slot_hints(array $entries, DateTimeImmutable $date, string $mealTime): array
{
    $entry = $entries[$date->format('Y-m-d')][$mealTime];
    // A re-use is faster; leftovers are already cooked, so only what is prepared fresh is left.
    $cooked = reuse_from($entries, $date, $mealTime);
    $reused = $cooked !== null;
    $leftovers = $reused && $entry['leftovers'] === 'reheats_well';
    $for = $reused ? null : reuse_for($entries, $date, $mealTime);
    $hints = match (true) {
        $leftovers && $cooked == previous_slot($date, $mealTime) => ['leftovers' => $mealTime === 'dinner' ? 'Reste vom Mittagessen' : 'Reste vom Vorabend'],
        $leftovers => ['leftovers' => 'Reste von ' . slot_name(...$cooked)],
        $reused => ['prepared' => 'Vorbereitetes von ' . slot_name(...$cooked)],
        $for == next_slot($date, $mealTime) => ['cook_double' => 'Doppelte Menge für ' . ($mealTime === 'lunch' ? 'den Abend' : 'morgen Mittag')],
        $for !== null => ['cook_double' => 'Doppelte Menge für ' . slot_name(...$for)],
        default => [],
    };
    if ($reused && [$date, $mealTime === 'dinner'] > [add_days($cooked[0], 2), $cooked[1] === 'dinner']) {
        $hints['reuse_old'] = 'Prüfen, ob noch frisch';
    }
    if (!$reused && $entry['advance_prep'] === 1) {
        $hints['advance_prep'] = MEAL_FLAGS['advance_prep'];
    }
    if (!$reused && $entry['prep_time'] === 'slow') {
        $hints['slow'] = 'Lange Zubereitung';
    }
    if ($entry['vegetable_level'] === 'raw_veggies_needed' || (!$leftovers && $entry['vegetable_level'] === 'side_dish')) {
        $hints[$entry['vegetable_level']] = MEAL_TAGS['vegetable_level']['values'][$entry['vegetable_level']];
    }
    if ($entry['child_factor'] === 'acquired_taste') {
        $hints['familiar_side'] = 'Vertraute Beilage dazu';
        $other = $entries[$date->format('Y-m-d')][$mealTime === 'lunch' ? 'dinner' : 'lunch'];
        if (($other['child_factor'] ?? null) === 'acquired_taste') {
            $hints['acquired_taste_twice'] = '2× gewöhnungsbedürftig an diesem Tag';
        }
    }
    if ($mealTime === 'dinner' && $entry['heaviness'] === 'heavy') {
        $hints['heavy_dinner'] = 'Schweres Abendessen';
    }
    $until = fresh_until($entry['shelf_life'], week_start($date));
    if (!$leftovers && $until !== null && $date > $until) {
        $hints["not_fresh_{$entry['shelf_life']}"] = 'Zutaten evtl. verdorben';
    }
    return $hints;
}

/**
 * [date, meal_time] of the slot where the meal of a slot is cooked first if the slot re-uses it, otherwise null (FR-39):
 * with reuse 1 and the same meal in an earlier slot up to REUSE_DAYS before, or for a `reheats_well` meal (leftovers)
 * also with reuse null and the same meal in the slot before. The nearest such slot may again re-use it.
 * $entries: see slot_html(); slots before them count as cooked.
 */
function reuse_from(array $entries, DateTimeImmutable $date, string $mealTime): ?array
{
    $entry = $entries[$date->format('Y-m-d')][$mealTime];
    if ($entry['meal_id'] === null) {
        return null;
    }
    $automatic = $entry['leftovers'] === 'reheats_well';
    $cooked = $slot = [$date, $mealTime];
    $reuse = $entry['reuse'] ?? null;
    // $i: slots back from $cooked.
    for ($i = 0; $i < 2 * REUSE_DAYS && ($reuse === 1 || ($reuse === null && $automatic && $i === 0)); $i++) {
        $slot = previous_slot(...$slot);
        $previous = $entries[$slot[0]->format('Y-m-d')][$slot[1]] ?? null;
        if ($previous === null) {
            break;
        }
        if ($previous['meal_id'] === $entry['meal_id']) {
            $cooked = $slot;
            $reuse = $previous['reuse'] ?? null;
            $i = -1;
        }
    }
    return $cooked == [$date, $mealTime] ? null : $cooked;
}

/** [date, meal_time] of the first later slot that re-uses the meal cooked in a slot, or null (FR-39). $entries: see slot_html(). */
function reuse_for(array $entries, DateTimeImmutable $date, string $mealTime): ?array
{
    $mealId = $entries[$date->format('Y-m-d')][$mealTime]['meal_id'];
    $slot = [$date, $mealTime];
    for ($i = 0; $i < 2 * REUSE_DAYS; $i++) {
        $slot = next_slot(...$slot);
        $next = $entries[$slot[0]->format('Y-m-d')][$slot[1]] ?? null;
        if ($next === null) {
            break;
        }
        if ($next['meal_id'] === $mealId && reuse_from($entries, ...$slot) == [$date, $mealTime]) {
            return $slot;
        }
    }
    return null;
}

/**
 * The re-use choice a slot offers (FR-39): [reuse to save, button label], or null if no earlier slot has its meal.
 * $entries: see slot_html().
 */
function reuse_choice(array $entries, DateTimeImmutable $date, string $mealTime): ?array
{
    if (reuse_from($entries, $date, $mealTime) !== null) {
        return [0, 'Frisch kochen'];
    }
    $entries[$date->format('Y-m-d')][$mealTime]['reuse'] = 1;
    $cooked = reuse_from($entries, $date, $mealTime);
    return $cooked === null ? null : [1, ($entries[$date->format('Y-m-d')][$mealTime]['leftovers'] === 'reheats_well'
        ? 'Reste' : 'Vorbereitetes') . ' von ' . slot_name(...$cooked) . ' verwenden'];
}

/** Meal time of the next meal to cook on $date: the first slot with a meal that is not past (FR-29). */
function upcoming_meal_time(array $entries, DateTimeImmutable $date): ?string
{
    foreach (array_keys(MEAL_TIMES) as $mealTime) {
        if ($entries[$date->format('Y-m-d')][$mealTime]['meal'] !== null && !is_past($date, $mealTime)) {
            return $mealTime;
        }
    }
    return null;
}

/** e.g. "Vorarbeit für morgen Mittag: Pizza", for the meals of the day after $date (FR-34). $entries: see slot_html(). */
function advance_prep_reminders(array $entries, DateTimeImmutable $date): array
{
    $next = add_days($date, 1);
    $reminders = [];
    foreach (MEAL_TIMES_SHORT as $mealTime => $label) {
        $entry = $entries[$next->format('Y-m-d')][$mealTime];
        if ($entry['meal'] !== null && isset(slot_hints($entries, $next, $mealTime)['advance_prep'])) {
            $reminders[] = "Vorarbeit für morgen $label: {$entry['meal']}";
        }
    }
    return $reminders;
}

/**
 * Entries of week blueprint $blueprint on the dates of the week starting on $weekStart, for the hints in the week blueprint
 * editor, with the days around them that the hints need (slot_html()); weeks alternate (FR-3). $blueprints: load_blueprints().
 */
function blueprint_entries(array $blueprints, int $blueprint, DateTimeImmutable $weekStart): array
{
    $entries = [];
    for ($i = -2 * REUSE_DAYS; $i <= 6 + REUSE_DAYS; $i++) {
        $date = add_days($weekStart, $i);
        $source = (int)floor($i / 7) % 2 === 0 ? $blueprint : 3 - $blueprint;
        foreach (array_keys(MEAL_TIMES) as $mealTime) {
            $entries[$date->format('Y-m-d')][$mealTime] = $blueprints[$source][week_day($date)][$mealTime] ?? EMPTY_ENTRY;
        }
    }
    return $entries;
}

/** Entries of the seven days of the week starting on $weekStart. $entries: see slot_html(). */
function week_slots(array $entries, DateTimeImmutable $weekStart): array
{
    $slots = [];
    foreach (week_days($weekStart) as $date) {
        array_push($slots, ...array_values($entries[$date->format('Y-m-d')]));
    }
    return $slots;
}

/** Whether $entry (a slot or a meal; null: none) has all values rated by rule $rule (BALANCE_RULES). */
function rule_applies(string $rule, ?array $entry): bool
{
    return array_filter(BALANCE_RULES[$rule]['where'], fn(int|string $value, string $column): bool =>
        ($entry[$column] ?? null) !== $value, ARRAY_FILTER_USE_BOTH) === [];
}

/**
 * Slots per rule of BALANCE_RULES, and slots without a meal (FR-35). $slots: week_slots().
 * @return array{counts: array<string, int>, unrated: int}
 */
function balance_counts(array $slots): array
{
    $counts = array_fill_keys(array_keys(BALANCE_RULES), 0);
    $unrated = 0;
    foreach ($slots as $slot) {
        if ($slot['meal'] === null) {
            $unrated++;
            continue;
        }
        foreach (array_keys($counts) as $rule) {
            $counts[$rule] += (int)rule_applies($rule, $slot);
        }
    }
    return ['counts' => $counts, 'unrated' => $unrated];
}

function rule_met(string $rule, int $count): bool
{
    ['min' => $min, 'max' => $max] = BALANCE_RULES[$rule];
    return $count >= $min && ($max === null || $count <= $max);
}

/** e.g. "max. 1", "1–2", "mind. 2" */
function rule_target(string $rule): string
{
    ['min' => $min, 'max' => $max] = BALANCE_RULES[$rule];
    return match (true) {
        $min === 0 => "max. $max",
        $max === null => "mind. $min",
        default => "{$min}–{$max}",
    };
}

/** [value, tag] for avatar_html(): the icon of the first rated value. */
function rule_icon(string $rule): array
{
    $where = BALANCE_RULES[$rule]['where'];
    $column = array_key_first($where);
    return isset(MEAL_TAGS[$column]) ? [$where[$column], $column] : [$column, null];
}

/** e.g. "Fisch" */
function rule_label(string $rule): string
{
    $where = BALANCE_RULES[$rule]['where'];
    $column = array_key_first($where);
    return BALANCE_RULES[$rule]['label'] ?? MEAL_TAGS[$column]['values'][$where[$column]] ?? MEAL_FLAGS[$column];
}

/** e.g. "Fisch 0 / 1–2" */
function rule_text(string $rule, int $count): string
{
    return rule_label($rule) . " $count / " . rule_target($rule);
}

/**
 * The rules of a week (FR-36): how many are not met; those with label, count, target and reason to open; the met ones
 * with a minimum by icon and count. $balance: balance_counts(). $level: of the heading.
 */
function balance_html(array $balance, int $level): string
{
    $notMet = '';
    $notMetCount = 0;
    $met = '';
    foreach ($balance['counts'] as $rule => $count) {
        $label = e(rule_label($rule));
        $target = e(rule_target($rule));
        if (!rule_met($rule, $count)) {
            $notMetCount++;
            $notMet .= '<li><details><summary>' . avatar_html(...rule_icon($rule))
                . "<span>$label</span><span><b>$count</b> $target</span></summary><p>" . e(BALANCE_RULES[$rule]['reason'])
                . '</p></details></li>';
        } elseif (BALANCE_RULES[$rule]['min'] > 0) {
            $met .= "<li title=\"$label: $target\">" . avatar_html(...rule_icon($rule))
                . "<span class=\"visually-hidden\">$label</span>$count</li>";
        }
    }
    $summary = $notMetCount === 0 ? '<p class="rules-met">Alles erfüllt</p>' : "<p class=\"rules-not-met\">$notMetCount nicht erfüllt</p>";
    $lists = ($notMet === '' ? '' : "<ul class=\"rules-not-met\" aria-label=\"Nicht erfüllt\">$notMet</ul>")
        . ($met === '' ? '' : "<ul class=\"rules-met\" aria-label=\"Erfüllt\">$met</ul>");
    $unrated = match ($balance['unrated']) {
        0 => '',
        1 => '<p class="muted">1 Mahlzeit ohne Gericht nicht bewertet</p>',
        default => '<p class="muted">' . e($balance['unrated']) . ' Mahlzeiten ohne Gericht nicht bewertet</p>',
    };
    return "<div class=\"balance\"><header><h$level>Ausgewogenheit</h$level>$summary</header>$lists$unrated</div>";
}

/**
 * Warnings if a slot of the week changes from $from to $to (a slot or a meal; null: no meal), for each rule whose count
 * changes and is then not met, e.g. "Dann 2× Fleisch (max. 1)." (FR-37). $slots: week_slots().
 * @return list<string>
 */
function balance_warnings(array $slots, ?array $from, ?array $to): array
{
    $counts = balance_counts($slots)['counts'];
    $warnings = [];
    foreach ($counts as $rule => $count) {
        $after = $count - (int)rule_applies($rule, $from) + (int)rule_applies($rule, $to);
        if ($after !== $count && !rule_met($rule, $after)) {
            $warnings[] = "Dann {$after}× " . rule_label($rule) . ' (' . rule_target($rule) . ').';
        }
    }
    return $warnings;
}

/** Freshness warning if the meal of $entry moves from $from to a later date after its ingredients keep (FR-20). */
function move_warning(array $entry, DateTimeImmutable $from, DateTimeImmutable $to): ?string
{
    $until = fresh_until($entry['shelf_life'], week_start($from));
    return $to > $from && $until !== null && $to > $until
        ? "Die Zutaten für {$entry['meal']} halten evtl. nicht bis " . weekday($to) . '.'
        : null;
}

/** Freshness warning if the meal of $entry is skipped or replaced although its ingredients keep only a few days (FR-20). */
function unused_warning(array $entry): ?string
{
    return $entry['meal'] !== null && isset(SHELF_LIFE_DAYS[$entry['shelf_life']])
        ? "Die Zutaten für {$entry['meal']} bleiben übrig und halten nur wenige Tage."
        : null;
}

/** e.g. "Dienstag Mittag" */
function slot_name(DateTimeImmutable $date, string $mealTime): string
{
    return weekday($date) . ' ' . MEAL_TIMES_SHORT[$mealTime];
}

/** Warning at *Zurücksetzen* if it also restores other slots (FR-19). $slots: reset_slots(), including this slot. */
function reset_warning(array $slots, DateTimeImmutable $date, string $mealTime): ?string
{
    $names = [];
    foreach ($slots as [$slotDate, $slotMealTime]) {
        if ($slotDate != $date || $slotMealTime !== $mealTime) {
            $names[] = slot_name($slotDate, $slotMealTime);
        }
    }
    $last = array_pop($names);
    return $last === null ? null : 'Setzt auch ' . ($names === [] ? '' : implode(', ', $names) . ' und ') . $last . ' zurück.';
}

/** Notice for a coming week that is not planned yet, for the next week with a link to *Planen* (FR-26). */
function planning_open_html(DateTimeImmutable $weekStart, array $week): string
{
    $next = add_days(week_start(today()), 7);
    if ($week['planned'] || $weekStart < $next) {
        return '';
    }
    return '<p class="planning-open">Planung offen' . ($weekStart == $next ? ' · <a href="/planning">Planen</a>' : '') . '</p>';
}

/**
 * Grocery list of a week (FR-31, FR-33). $entries: load_entries() of the week; $ingredients: load_ingredients().
 * meals: the meals using an ingredient, in the order of the week, count: number of slots.
 * @return array{categories: array<string, list<array{name: string, name_key: string, meals: list<array{meal: string, count: int}>}>>,
 *     without: list<array{meal: string, count: int}>}
 */
function grocery_list(array $entries, array $ingredients): array
{
    $meals = [];
    foreach ($entries as $slots) {
        foreach ($slots as $entry) {
            if ($entry['meal_id'] !== null) {
                $meals[$entry['meal_id']] ??= ['meal' => $entry['meal'], 'count' => 0];
                $meals[$entry['meal_id']]['count']++;
            }
        }
    }
    $items = [];
    $without = [];
    foreach ($meals as $mealId => $meal) {
        if (!isset($ingredients[$mealId])) {
            $without[] = $meal;
        }
        foreach ($ingredients[$mealId] ?? [] as $ingredient) {
            $items[$ingredient['category']][$ingredient['name_key']] ??=
                ['name' => $ingredient['name'], 'name_key' => $ingredient['name_key'], 'meals' => []];
            $items[$ingredient['category']][$ingredient['name_key']]['meals'][] = $meal;
        }
    }
    $categories = [];
    foreach (array_keys(INGREDIENT_CATEGORIES) as $category) {
        if (isset($items[$category])) {
            $categories[$category] = array_values($items[$category]);
            usort($categories[$category], fn(array $a, array $b): int => strcmp(sort_key($a['name']), sort_key($b['name'])));
        }
    }
    return ['categories' => $categories, 'without' => $without];
}

/**
 * Ingredient names of a meal by category, categories in the order of FR-28, names in the order of the meal form.
 * $ingredients: load_ingredients() of the meal.
 * @return array<string, list<string>> category => names
 */
function ingredients_by_category(array $ingredients): array
{
    $groups = array_fill_keys(array_keys(INGREDIENT_CATEGORIES), []);
    foreach ($ingredients as $ingredient) {
        $groups[$ingredient['category']][] = $ingredient['name'];
    }
    return array_filter($groups);
}

/** e.g. "Spaghetti Bolognese 2×, Lasagne". $meals: see grocery_list(). */
function grocery_meals_text(array $meals): string
{
    return implode(', ', array_map(fn(array $meal): string => $meal['meal'] . ($meal['count'] > 1 ? " {$meal['count']}×" : ''), $meals));
}

function flash_html(?array $flash): string
{
    if ($flash === null) {
        return '';
    }
    $class = $flash['error'] ? 'flash error' : 'flash success';
    return '<p class="' . $class . '" role="' . ($flash['error'] ? 'alert' : 'status') . '">' . e($flash['text']) . '</p>';
}
