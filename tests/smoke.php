<?php

declare(strict_types=1);

// Smoke tests. Usage: php tests/smoke.php (uses a temporary data folder, never data/).

require __DIR__ . '/../src/app.php';

$failures = 0;

function check(string $name, bool $ok): void
{
    global $failures;
    echo ($ok ? 'ok    ' : 'FAIL  ') . $name . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

function throws(callable $fn, string $class): bool
{
    try {
        $fn();
    } catch (Throwable $e) {
        return $e instanceof $class;
    }
    return false;
}

/** A valid meal: the first value of each tag unless given in $tags. */
function meal_input(string $name, array $tags = []): array
{
    $meal = ['name' => $name];
    foreach (MEAL_TAGS as $tag => $definition) {
        $meal[$tag] = $tags[$tag] ?? array_key_first($definition['values']);
    }
    return $meal;
}

$tmp = sys_get_temp_dir() . '/menuplan-smoke-' . bin2hex(random_bytes(4));
mkdir($tmp);

// --- Calendar --------------------------------------------------------------

$start = parse_date('2026-01-17');
check('week starts on Saturday', week_start($start) == $start && week_start(add_days($start, 1)) == $start
    && week_start(add_days($start, 6)) == $start && week_start(add_days($start, 7)) == add_days($start, 7)
    && week_start(add_days($start, -1)) == add_days($start, -7));
check('days of a week: 1 = Saturday, 7 = Friday', week_day($start) === 1 && week_day(add_days($start, 6)) === 7
    && week_day_name(1) === 'Samstag' && week_day_name(3) === 'Montag' && week_day_name(7) === 'Freitag');
$consecutive = true;
for ($date = parse_date('2025-01-01'); $date < parse_date('2028-12-31'); $date = add_days($date, 1)) {
    $consecutive = $consecutive && week_day(add_days($date, 1)) === week_day($date) % 7 + 1
        && week_start($date)->format('N') === '6' && weeks_between(week_start($date), week_start(add_days($date, 7))) === 1;
}
check('week days are consecutive and weeks start on Saturday 2025–2028 (incl. DST changes)', $consecutive);
check('weeks between two week starts', weeks_between($start, add_days($start, 14)) === 2
    && weeks_between($start, add_days($start, -7)) === -1);
check('week dates within and across months', format_week_dates($start) === '17.–23.1.'
    && format_week_dates(parse_date('2026-11-28')) === '28.11.–4.12.');
check('invalid dates are rejected', parse_date('2026-02-30') === null && parse_date('2026-1-5') === null
    && parse_date('x') === null);
check('slot before lunch is dinner of the day before', previous_slot($start, 'lunch') == [add_days($start, -1), 'dinner']
    && previous_slot($start, 'dinner') == [$start, 'lunch']);
check('slot after dinner is lunch of the next day', next_slot($start, 'dinner') == [add_days($start, 1), 'lunch']
    && next_slot($start, 'lunch') == [$start, 'dinner']);
check('ingredients keep until Monday (short), Thursday (medium), all week (long)',
    fresh_until('short', parse_date('2026-11-07')) == parse_date('2026-11-09')
    && fresh_until('medium', parse_date('2026-11-07')) == parse_date('2026-11-12')
    && fresh_until('long', parse_date('2026-11-07')) === null);
$shortMeal = ['meal' => 'Fisch', 'shelf_life' => 'short'];
$mediumMeal = ['meal' => 'Poulet', 'shelf_life' => 'medium'];
check('freshness warning when a meal moves later than its ingredients keep',
    move_warning($shortMeal, parse_date('2026-11-08'), parse_date('2026-11-10')) === 'Die Zutaten für Fisch halten evtl. nicht bis Dienstag.'
    && move_warning($shortMeal, parse_date('2026-11-07'), parse_date('2026-11-09')) === null
    && move_warning($shortMeal, parse_date('2026-11-11'), parse_date('2026-11-10')) === null
    && move_warning($mediumMeal, parse_date('2026-11-09'), parse_date('2026-11-12')) === null
    && move_warning($mediumMeal, parse_date('2026-11-09'), parse_date('2026-11-13')) !== null
    && move_warning(['meal' => 'Reis', 'shelf_life' => 'long'], parse_date('2026-11-07'), parse_date('2026-11-13')) === null);
check('freshness warning when a short or medium meal is skipped or replaced',
    unused_warning($shortMeal) === 'Die Zutaten für Fisch bleiben übrig und halten nur wenige Tage.'
    && unused_warning($mediumMeal) !== null
    && unused_warning(['meal' => 'Reis', 'shelf_life' => 'long']) === null
    && unused_warning(['meal' => null, 'note' => 'x']) === null);
check('German long date', format_long_date(parse_date('2026-11-07')) === 'Samstag, 7. November 2026');
check('German date without weekday', format_date(parse_date('2026-11-07')) === '7. November 2026');
check('today uses Europe/Zurich',
    today()->format('Y-m-d') === (new DateTimeImmutable('now', new DateTimeZone('Europe/Zurich')))->format('Y-m-d'));

// --- Database ----------------------------------------------------------------

$db = open_db("$tmp/unit");
check('schema created with SCHEMA_VERSION', schema_version($db) === SCHEMA_VERSION);
check('reopening keeps the schema', schema_version(open_db("$tmp/unit")) === SCHEMA_VERSION);
$otherVersionDb = open_db("$tmp/version");
$otherVersionDb->exec('PRAGMA user_version = ' . (SCHEMA_VERSION + 1));
check('database with another schema version is refused', throws(fn() => open_db("$tmp/version"), RuntimeException::class));
mkdir("$tmp/migration");
$oldDb = new PDO("sqlite:$tmp/migration/db.sqlite");
$oldDb->exec(file_get_contents(__DIR__ . '/fixtures/schema-v1.sql'));
$oldDb->exec("INSERT INTO meal (name, name_key, protein_source, heaviness, prep_time, child_factor, shelf_life, leftovers,
    vegetable_level) VALUES ('Pizza', 'pizza', 'dairy_cheese', 'heavy', 'slow', 'high_flyer', 'medium', 'eat_fresh', 'raw_veggies_needed')");
$oldDb = null;
$migratedDb = open_db("$tmp/migration");
$migrationBackup = new PDO("sqlite:$tmp/migration/backups/before-v" . SCHEMA_VERSION . '.sqlite');
$schemaOf = fn(PDO $db): array => array_map(fn(array $row): array => ['sql' => preg_replace('/\s+/', '', (string)$row['sql'])] + $row,
    $db->query('SELECT type, name, tbl_name, sql FROM sqlite_master ORDER BY name')->fetchAll());
check('migration from schema version 1: same schema as a new database, backup before', schema_version($migratedDb) === SCHEMA_VERSION
    && $schemaOf($migratedDb) === $schemaOf($db) && schema_version($migrationBackup) === 1
    && $migrationBackup->query('SELECT name FROM meal')->fetchColumn() === 'Pizza');
check('migration keeps the meals, without advance preparation and oily fish',
    $migratedDb->query('SELECT name, advance_prep, oily_fish FROM meal')->fetchAll() === [['name' => 'Pizza', 'advance_prep' => 0, 'oily_fish' => 0]]);
check('text is trimmed and whitespace collapsed', clean_text("  Älpler\t magronen \n") === 'Älpler magronen');
check('text over 100 characters is rejected', throws(fn() => clean_text(str_repeat('ä', 101)), UserError::class));
check('invalid UTF-8 is rejected', throws(fn() => clean_text("\xff"), UserError::class));

$mealCount = fn(): int => (int)$db->query('SELECT COUNT(*) FROM meal')->fetchColumn();
$aelplerId = create_meal($db, meal_input('Älplermagronen'));
check('new meal with all tags is created', $mealCount() === 1 && find_meal_id($db, 'Älplermagronen') === $aelplerId);
check('meal names are unique case-insensitively (umlauts)',
    throws(fn() => create_meal($db, meal_input('ÄLPLERMAGRONEN')), UserError::class) && $mealCount() === 1);
check('meal is found case-insensitively', find_meal_id($db, 'älplermagronen') === $aelplerId
    && find_meal_id($db, 'Rösti') === null);
$missingTag = meal_input('Rösti');
unset($missingTag['shelf_life']);
check('meal without a value for every tag is rejected', throws(fn() => create_meal($db, $missingTag), UserError::class));
check('meal with an unknown tag value is rejected',
    throws(fn() => create_meal($db, meal_input('Rösti', ['heaviness' => 'x'])), UserError::class));
check('meal without a name is rejected', throws(fn() => create_meal($db, meal_input('')), UserError::class));
check('database rejects unknown tag values', throws(fn() => $db->exec("INSERT INTO meal VALUES
    (99, 'x', 'x', 'beef_pork', 'light', 'quick', 'high_flyer', 'short', 'eat_fresh', 'main_component', NULL, 0)"), PDOException::class));
preg_match_all('/\((\w+) IN\s*\(([^)]*)\)/', file_get_contents(ROOT_DIR . '/db/schema.sql'), $match, PREG_SET_ORDER);
$schemaTags = [];
foreach ($match as [, $column, $values]) {
    $schemaTags[$column] = preg_match_all("/'(\w+)'/", $values, $valueMatch) ? $valueMatch[1] : [];
}
$schemaCategories = $schemaTags['category'];
unset($schemaTags['blueprint'], $schemaTags['meal_time'], $schemaTags['planned'], $schemaTags['swap'],
    $schemaTags['partner_meal_time'], $schemaTags['moved'], $schemaTags['category'], $schemaTags['advance_prep'],
    $schemaTags['reuse']);
check('MEAL_TAGS has the same tags and values as db/schema.sql',
    $schemaTags === array_map(fn(array $definition): array => array_keys($definition['values']), MEAL_TAGS));
check('INGREDIENT_CATEGORIES has the same values as db/schema.sql', $schemaCategories === array_keys(INGREDIENT_CATEGORIES));

save_blueprint_slot($db, 1, 2, 'lunch', $aelplerId, null);
check('slot holds the meal', load_blueprints($db)[1][2]['lunch']['meal'] === 'Älplermagronen');
save_blueprint_slot($db, 2, 3, 'lunch', null, 'Eltern kochen');
check('slot holds a note', load_blueprints($db)[2][3]['lunch']['note'] === 'Eltern kochen'
    && load_blueprints($db)[2][3]['lunch']['meal'] === null);
save_blueprint_slot($db, 2, 3, 'lunch', null, null);
check('saving neither meal nor note empties the slot', !isset(load_blueprints($db)[2]));
check('slot cannot hold a meal and a note',
    throws(fn() => $db->exec("INSERT INTO blueprint_slot VALUES (1, 5, 'lunch', 1, 'x')"), PDOException::class));
check('database rejects week blueprint 0 and an eighth day',
    throws(fn() => $db->exec("INSERT INTO blueprint_slot VALUES (0, 1, 'lunch', NULL, 'x')"), PDOException::class)
    && throws(fn() => $db->exec("INSERT INTO blueprint_slot VALUES (1, 8, 'lunch', NULL, 'x')"), PDOException::class));

$birchermuesliId = create_meal($db, meal_input('Birchermüesli'));
save_blueprint_slot($db, 1, 4, 'dinner', $birchermuesliId, null);
$ids = array_column(list_meals($db), 'id', 'name');
check('meals sorted with umlauts like base letters', array_keys($ids) === ['Älplermagronen', 'Birchermüesli']);
check('rename to an existing name is rejected',
    throws(fn() => update_meal($db, $birchermuesliId, meal_input('ÄLPLERMAGRONEN')), UserError::class));
update_meal($db, $birchermuesliId, meal_input('BIRCHERMÜESLI', ['protein_source' => 'dairy_cheese', 'leftovers' => 'eat_fresh']));
$meal = find_meal($db, $birchermuesliId);
check('update changes name case and tags', $meal['name'] === 'BIRCHERMÜESLI'
    && $meal['protein_source'] === 'dairy_cheese' && $meal['leftovers'] === 'eat_fresh' && $meal['uses'] === 1);
check('update of a deleted meal is rejected', throws(fn() => update_meal($db, 999, meal_input('x')), UserError::class));
check('unknown meal is not found', find_meal($db, 999) === null);
check('meal used in a week blueprint cannot be deleted', throws(fn() => delete_meal($db, $aelplerId, today()), UserError::class));
delete_meal($db, create_meal($db, meal_input('Unused')), today());
check('unused meal can be deleted', $mealCount() === 2);
$doughId = create_meal($db, meal_input('Pizza') + ['advance_prep' => true]);
$doughSaved = find_meal($db, $doughId)['advance_prep'];
update_meal($db, $doughId, meal_input('Pizza'));
check('advance preparation: no by default, saved and changed', find_meal($db, $aelplerId)['advance_prep'] === 0
    && $doughSaved === 1 && find_meal($db, $doughId)['advance_prep'] === 0);
check('database rejects other values for advance preparation',
    throws(fn() => $db->exec("UPDATE meal SET advance_prep = 2 WHERE id = $doughId"), PDOException::class));
delete_meal($db, $doughId, today());
$salmonId = create_meal($db, meal_input('Lachs', ['protein_source' => 'fish']) + ['oily_fish' => true]);
$salmonSaved = find_meal($db, $salmonId)['oily_fish'];
update_meal($db, $salmonId, meal_input('Lachs', ['protein_source' => 'meat']) + ['oily_fish' => true]);
check('oily fish: no by default, saved for fish only', find_meal($db, $aelplerId)['oily_fish'] === 0 && $salmonSaved === 1
    && find_meal($db, $salmonId)['oily_fish'] === 0);
check('database rejects oily fish for other protein sources and other values',
    throws(fn() => $db->exec("UPDATE meal SET oily_fish = 1 WHERE id = $salmonId"), PDOException::class)
    && throws(fn() => $db->exec("UPDATE meal SET protein_source = 'fish', oily_fish = 2 WHERE id = $salmonId"), PDOException::class));
delete_meal($db, $salmonId, today());

// Ingredients and recipe link (FR-27 to FR-29).
$ingredientCount = fn(): int => (int)$db->query('SELECT COUNT(*) FROM ingredient')->fetchColumn();
$soupId = create_meal($db, meal_input('Suppe') + ['recipe_url' => ' https://example.com/suppe ', 'ingredients' => [
    ['name' => ' Karotten ', 'category' => 'fruit_vegetables'], ['name' => '', 'category' => ''],
    ['name' => 'Lauch', 'category' => 'fruit_vegetables'], ['name' => 'KAROTTEN', 'category' => 'other']]]);
$soup = find_meal($db, $soupId);
check('ingredients by category: order of the categories, then of the meal form', ingredients_by_category([
    ['name' => 'Butter', 'category' => 'dairy_eggs_ready_meals'], ['name' => 'Lauch', 'category' => 'fruit_vegetables'],
    ['name' => 'Karotten', 'category' => 'fruit_vegetables']]) === ['fruit_vegetables' => ['Lauch', 'Karotten'],
    'dairy_eggs_ready_meals' => ['Butter']] && ingredients_by_category([]) === []);
check('meal with recipe link and ingredients: trimmed, empty and repeated names dropped, order kept',
    $soup['recipe_url'] === 'https://example.com/suppe' && array_column($soup['ingredients'], 'name') === ['Karotten', 'Lauch']
    && array_column($soup['ingredients'], 'category') === ['fruit_vegetables', 'fruit_vegetables']);
check('new ingredient name without a category is rejected, nothing saved', throws(fn() => create_meal($db, meal_input('Eintopf')
    + ['ingredients' => [['name' => 'Speck', 'category' => '']]]), UserError::class) && find_meal_id($db, 'Eintopf') === null);
check('unknown category is rejected', throws(fn() => create_meal($db, meal_input('Eintopf')
    + ['ingredients' => [['name' => 'Speck', 'category' => 'x']]]), UserError::class));
$stewId = create_meal($db, meal_input('Eintopf') + ['ingredients' => [['name' => 'karotten', 'category' => ''],
    ['name' => 'Speck', 'category' => 'meat_fish']]]);
check('known ingredient name (any case) without a category keeps its category, one row per name',
    load_ingredients($db, $stewId)[$stewId][0] === ['name' => 'karotten', 'name_key' => 'karotten', 'category' => 'fruit_vegetables']
    && $ingredientCount() === 3);
update_meal($db, $stewId, meal_input('Eintopf') + ['ingredients' => [['name' => 'Karotten', 'category' => 'other']]]);
check('a changed category applies to all meals; unused ingredient names are deleted',
    find_meal($db, $soupId)['ingredients'][0] === ['name' => 'Karotten', 'name_key' => 'karotten', 'category' => 'other']
    && $ingredientCount() === 2);
check('meal list counts ingredients', array_column(list_meals($db), 'ingredients', 'name') === ['Älplermagronen' => 0,
    'BIRCHERMÜESLI' => 0, 'Eintopf' => 1, 'Suppe' => 2]);
$ratedColumns = array_merge(...array_values(array_map(fn(array $rule): array => array_keys($rule['where']), BALANCE_RULES)));
check('meal list has the tags rated by the health balance (FR-37)',
    array_filter(list_meals($db), fn(array $meal): bool => array_diff($ratedColumns, array_keys($meal)) !== []) === []);
check('recipe link: http(s) only, no spaces, at most 2000 characters', clean_url(' ') === null
    && clean_url('HTTPS://example.com/rösti?a=1#b') === 'HTTPS://example.com/rösti?a=1#b'
    && throws(fn() => clean_url('javascript:alert(1)'), UserError::class) && throws(fn() => clean_url('ftp://x'), UserError::class)
    && throws(fn() => clean_url('https://'), UserError::class) && throws(fn() => clean_url('https://a b'), UserError::class)
    && throws(fn() => clean_url('https://x/' . str_repeat('a', 2000)), UserError::class)
    && throws(fn() => clean_url(['https://x']), UserError::class));
check('database rejects a recipe link without http(s)',
    throws(fn() => $db->exec("UPDATE meal SET recipe_url = 'javascript:x' WHERE id = $soupId"), PDOException::class));
delete_meal($db, $stewId, today());
delete_meal($db, $soupId, today());
check('deleting meals deletes their ingredients', $ingredientCount() === 0
    && (int)$db->query('SELECT COUNT(*) FROM meal_ingredient')->fetchColumn() === 0);

$groceries = grocery_list([
    '2026-01-17' => ['lunch' => ['meal_id' => 1, 'meal' => 'Suppe'], 'dinner' => ['meal_id' => 1, 'meal' => 'Suppe']],
    '2026-01-18' => ['lunch' => ['meal_id' => null, 'meal' => null], 'dinner' => ['meal_id' => 2, 'meal' => 'Eintopf']],
    '2026-01-19' => ['lunch' => ['meal_id' => 3, 'meal' => 'Raclette'], 'dinner' => ['meal_id' => 3, 'meal' => 'Raclette']],
], [
    1 => [['name' => 'Lauch', 'name_key' => 'lauch', 'category' => 'fruit_vegetables'],
        ['name' => 'Brot', 'name_key' => 'brot', 'category' => 'bread_pastries'],
        ['name' => 'Äpfel', 'name_key' => 'äpfel', 'category' => 'fruit_vegetables']],
    2 => [['name' => 'Lauch', 'name_key' => 'lauch', 'category' => 'fruit_vegetables'],
        ['name' => 'Speck', 'name_key' => 'speck', 'category' => 'meat_fish']],
    9 => [['name' => 'Reis', 'name_key' => 'reis', 'category' => 'pasta_condiments_canned']],
]);
check('grocery list: categories in their order, names sorted, each once with its meals and slot count',
    array_keys($groceries['categories']) === ['fruit_vegetables', 'meat_fish', 'bread_pastries']
    && array_column($groceries['categories']['fruit_vegetables'], 'name') === ['Äpfel', 'Lauch']
    && grocery_meals_text($groceries['categories']['fruit_vegetables'][1]['meals']) === 'Suppe 2×, Eintopf'
    && grocery_meals_text($groceries['categories']['meat_fish'][0]['meals']) === 'Eintopf');
check('grocery list: meals without ingredients', grocery_meals_text($groceries['without']) === 'Raclette 2×');

// Woche 1 from Saturday 2026-01-17 (first use), so the week before is Woche 2.
putenv('MENUPLAN_NOW=2026-01-17 12:00');
$d = fn(string $date): DateTimeImmutable => parse_date($date);
$hintDb = open_db("$tmp/hints");
plan_current_week($hintDb);
$hintMeal = fn(string $name, array $tags): int => create_meal($hintDb, meal_input($name, ['shelf_life' => 'long'] + $tags));
$soup = $hintMeal('Suppe', ['leftovers' => 'reheats_well', 'prep_time' => 'slow', 'vegetable_level' => 'main_component']);
$pizza = $hintMeal('Pizza', ['leftovers' => 'eat_fresh', 'vegetable_level' => 'raw_veggies_needed']);
$schnitzel = $hintMeal('Schnitzel', ['leftovers' => 'reheats_well', 'vegetable_level' => 'side_dish']);
save_blueprint_slot($hintDb, 2, 7, 'dinner', $soup, null);       // Fri 2026-01-16
save_blueprint_slot($hintDb, 1, 1, 'lunch', $soup, null);        // Sat 2026-01-17
save_blueprint_slot($hintDb, 1, 2, 'lunch', $pizza, null);       // Sun 2026-01-18
save_blueprint_slot($hintDb, 1, 2, 'dinner', $pizza, null);
save_blueprint_slot($hintDb, 1, 3, 'lunch', $schnitzel, null);   // Mon 2026-01-19
save_blueprint_slot($hintDb, 1, 3, 'dinner', $schnitzel, null);
$hintEntries = load_entries($hintDb, $d('2026-01-15'), $d('2026-01-20'));
check('reheatable meal in the next slot: cook double (also from Friday of Woche 2 to Saturday of Woche 1)',
    slot_hints($hintEntries, $d('2026-01-16'), 'dinner') === ['cook_double' => 'Doppelte Menge für morgen Mittag', 'slow' => 'Lange Zubereitung']);
check('same reheatable meal in the slot before: leftovers only',
    slot_hints($hintEntries, $d('2026-01-17'), 'lunch') === ['leftovers' => 'Reste vom Vorabend']);
check('same meal that must be eaten fresh: no leftover hints', slot_hints($hintEntries, $d('2026-01-18'), 'lunch') === ['raw_veggies_needed' => 'Rohkost dazu']
    && slot_hints($hintEntries, $d('2026-01-18'), 'dinner') === ['raw_veggies_needed' => 'Rohkost dazu']);
check('lunch and dinner the same: cook double for the evening, vegetable side dish hint',
    slot_hints($hintEntries, $d('2026-01-19'), 'lunch') === ['cook_double' => 'Doppelte Menge für den Abend', 'side_dish' => 'Gemüsebeilage kochen']
    && slot_hints($hintEntries, $d('2026-01-19'), 'dinner') === ['leftovers' => 'Reste vom Mittagessen']);
check('no hints for a neighbour outside the loaded dates', slot_hints(load_entries($hintDb, $d('2026-01-16'), $d('2026-01-16')),
    $d('2026-01-16'), 'dinner') === ['slow' => 'Lange Zubereitung']);
putenv('MENUPLAN_NOW=2026-01-15 12:00');
check('week view: hints below the meal, no tags', slot_html($hintEntries, $d('2026-01-16'), 'dinner', 'week') === '<p class="meal-name">Suppe</p>'
    . '<ul class="hints" aria-label="Hinweise"><li class="hint-cook_double">Doppelte Menge für morgen Mittag</li>'
    . '<li class="hint-slow">Lange Zubereitung</li></ul>');
$dayHtml = slot_html($hintEntries, $d('2026-01-16'), 'dinner', 'day');
check('day view: protein avatar, summary tags with label and icon class, hints', str_contains($dayHtml,
    '<span class="avatar tag-protein_source-meat" aria-hidden="true"></span>')
    && str_contains($dayHtml, '<span role="listitem" class="tag-prep_time-slow"><span class="visually-hidden">'
        . 'Zubereitungszeit: </span>Lang (&gt; 40 Min.)</span>')
    && substr_count($dayHtml, '<span role="listitem" class="tag-') === count(SUMMARY_TAGS)
    && str_contains($dayHtml, '<li class="hint-cook_double">Doppelte Menge für morgen Mittag</li>')
    && !str_contains($dayHtml, 'hint-slow'));
putenv('MENUPLAN_NOW=2026-01-17 12:00');
check('past slot: no hints', slot_html($hintEntries, $d('2026-01-16'), 'dinner', 'week') === '<p class="meal-name">Suppe</p>'
    && !str_contains(slot_html($hintEntries, $d('2026-01-16'), 'dinner', 'day'), 'hints'));
$fish = create_meal($hintDb, meal_input('Fisch', ['shelf_life' => 'short', 'leftovers' => 'eat_fresh']));
$chicken = create_meal($hintDb, meal_input('Poulet', ['shelf_life' => 'medium', 'leftovers' => 'eat_fresh']));
save_blueprint_slot($hintDb, 1, 3, 'lunch', $fish, null);        // Mon 2026-01-19: keeps until Monday
save_blueprint_slot($hintDb, 1, 4, 'lunch', $fish, null);        // Tue 2026-01-20
save_blueprint_slot($hintDb, 1, 6, 'dinner', $chicken, null);    // Thu 2026-01-22: keeps until Thursday
save_blueprint_slot($hintDb, 1, 7, 'dinner', $chicken, null);    // Fri 2026-01-23
save_date_slot($hintDb, true, $d('2026-01-21'), 'lunch', $fish, null);
$freshEntries = load_entries($hintDb, $d('2026-01-18'), $d('2026-01-24'));
$notFresh = fn(string $shelfLife): array => ["not_fresh_$shelfLife" => 'Zutaten evtl. verdorben'];
check('meal planned after its ingredients keep: hint, from the week blueprint or a swap',
    slot_hints($freshEntries, $d('2026-01-19'), 'lunch') === [] && slot_hints($freshEntries, $d('2026-01-20'), 'lunch') === $notFresh('short')
    && slot_hints($freshEntries, $d('2026-01-21'), 'lunch') === $notFresh('short')
    && slot_hints($freshEntries, $d('2026-01-22'), 'dinner') === [] && slot_hints($freshEntries, $d('2026-01-23'), 'dinner') === $notFresh('medium')
    && str_contains(slot_html($freshEntries, $d('2026-01-20'), 'lunch', 'planning'), '<li class="hint-not_fresh_short">Zutaten evtl. verdorben</li>'));
check('freshness hint only when planning, not in the day and week view',
    !str_contains(slot_html($freshEntries, $d('2026-01-20'), 'lunch', 'day'), 'not_fresh')
    && !str_contains(slot_html($freshEntries, $d('2026-01-20'), 'lunch', 'week'), 'not_fresh'));
$curry = create_meal($hintDb, meal_input('Curry', ['shelf_life' => 'short', 'leftovers' => 'reheats_well', 'prep_time' => 'slow',
    'vegetable_level' => 'raw_veggies_needed', 'child_factor' => 'acquired_taste']));
save_blueprint_slot($hintDb, 1, 5, 'dinner', $curry, null);      // Wed 2026-01-21
save_blueprint_slot($hintDb, 1, 6, 'lunch', $curry, null);       // Thu 2026-01-22
$curryEntries = load_entries($hintDb, $d('2026-01-20'), $d('2026-01-23'));
check('acquired taste: familiar side for the children',
    slot_hints($curryEntries, $d('2026-01-21'), 'dinner') === ['cook_double' => 'Doppelte Menge für morgen Mittag',
        'slow' => 'Lange Zubereitung', 'raw_veggies_needed' => 'Rohkost dazu', 'familiar_side' => 'Vertraute Beilage dazu',
        'not_fresh_short' => 'Zutaten evtl. verdorben']
    && str_contains(slot_html($curryEntries, $d('2026-01-21'), 'dinner', 'day'), '<li class="hint-familiar_side">Vertraute Beilage dazu</li>'));
$hintKinds = fn(string $view): array => preg_match_all('/<li class="hint-(\w+)"/', slot_html($curryEntries, $d('2026-01-21'), 'dinner', $view), $m) ? $m[1] : [];
check('hints per view: cooking (day), looking ahead (week), deciding (planning)',
    $hintKinds('day') === ['cook_double', 'raw_veggies_needed', 'familiar_side']
    && $hintKinds('week') === ['cook_double', 'slow']
    && $hintKinds('planning') === ['cook_double', 'slow', 'not_fresh_short']);
check('planning view: protein source with icon and text, no other tags',
    str_contains(slot_html($curryEntries, $d('2026-01-21'), 'dinner', 'planning'), '<p class="meal-name">Curry</p>'
        . '<span class="tags" role="list" aria-label="Eigenschaften"><span role="listitem" class="tag-protein_source-meat">'
        . '<span class="visually-hidden">Proteinquelle: </span>Fleisch</span></span><ul class="hints"')
    && !str_contains(slot_html($curryEntries, $d('2026-01-21'), 'dinner', 'week'), 'class="tags"'));
check('leftovers: only the hints for what is prepared fresh', slot_hints($curryEntries, $d('2026-01-22'), 'lunch')
    === ['leftovers' => 'Reste vom Vorabend', 'raw_veggies_needed' => 'Rohkost dazu', 'familiar_side' => 'Vertraute Beilage dazu']);
$chili = create_meal($hintDb, meal_input('Chili', ['shelf_life' => 'long', 'leftovers' => 'eat_fresh', 'heaviness' => 'heavy',
    'child_factor' => 'acquired_taste']));
save_blueprint_slot($hintDb, 2, 2, 'lunch', $curry, null);       // Sun 2026-01-25 (Woche 2)
save_blueprint_slot($hintDb, 2, 2, 'dinner', $chili, null);
save_blueprint_slot($hintDb, 2, 3, 'lunch', $chili, null);       // Mon 2026-01-26
$chiliEntries = load_entries($hintDb, $d('2026-01-24'), $d('2026-01-27'));
$chiliKinds = fn(string $date, string $mealTime, string $view): array =>
    preg_match_all('/<li class="hint-(\w+)"/', slot_html($chiliEntries, $d($date), $mealTime, $view), $m) ? $m[1] : [];
check('two acquired tastes on a date: hint on both, also with leftovers; heavy dinner: hint, not at lunch',
    slot_hints($chiliEntries, $d('2026-01-25'), 'lunch') === ['slow' => 'Lange Zubereitung', 'raw_veggies_needed' => 'Rohkost dazu',
        'familiar_side' => 'Vertraute Beilage dazu', 'acquired_taste_twice' => '2× gewöhnungsbedürftig an diesem Tag']
    && slot_hints($chiliEntries, $d('2026-01-25'), 'dinner') === ['familiar_side' => 'Vertraute Beilage dazu',
        'acquired_taste_twice' => '2× gewöhnungsbedürftig an diesem Tag', 'heavy_dinner' => 'Schweres Abendessen']
    && slot_hints($chiliEntries, $d('2026-01-26'), 'lunch') === ['familiar_side' => 'Vertraute Beilage dazu']
    && slot_hints(load_entries($hintDb, $d('2026-01-21'), $d('2026-01-23')), $d('2026-01-22'), 'lunch') === ['leftovers' => 'Reste vom Vorabend',
        'raw_veggies_needed' => 'Rohkost dazu', 'familiar_side' => 'Vertraute Beilage dazu']);
check('acquired taste twice and heavy dinner: when deciding only',
    $chiliKinds('2026-01-25', 'dinner', 'planning') === ['acquired_taste_twice', 'heavy_dinner']
    && $chiliKinds('2026-01-25', 'dinner', 'day') === ['familiar_side'] && $chiliKinds('2026-01-25', 'dinner', 'week') === []
    && str_contains(slot_html($chiliEntries, $d('2026-01-25'), 'dinner', 'planning'),
        '<li class="hint-acquired_taste_twice">2× gewöhnungsbedürftig an diesem Tag</li><li class="hint-heavy_dinner">Schweres Abendessen</li>'));
$upcomingAt = function (string $now, string $date) use ($curryEntries, $d): ?string {
    putenv("MENUPLAN_NOW=$now");
    $mealTime = upcoming_meal_time($curryEntries, $d($date));
    putenv('MENUPLAN_NOW=2026-01-17 12:00');
    return $mealTime;
};
check('next meal to cook: first slot with a meal that is not past', $upcomingAt('2026-01-21 13:59', '2026-01-21') === 'lunch'
    && $upcomingAt('2026-01-21 14:00', '2026-01-21') === 'dinner' && $upcomingAt('2026-01-23 10:00', '2026-01-23') === 'dinner'
    && $upcomingAt('2026-01-24 10:00', '2026-01-23') === null);
$zopf = create_meal($hintDb, meal_input('Zopf', ['shelf_life' => 'long', 'leftovers' => 'reheats_well']) + ['advance_prep' => true]);
save_blueprint_slot($hintDb, 2, 1, 'lunch', $zopf, null);        // Sat 2026-01-24 (Woche 2)
save_blueprint_slot($hintDb, 2, 1, 'dinner', $zopf, null);
$zopfEntries = load_entries($hintDb, $d('2026-01-24'), $d('2026-01-24'));
check('advance preparation: hint, but not for leftovers', slot_hints($zopfEntries, $d('2026-01-24'), 'lunch')
    === ['cook_double' => 'Doppelte Menge für den Abend', 'advance_prep' => 'Vorarbeit nötig']
    && slot_hints($zopfEntries, $d('2026-01-24'), 'dinner') === ['leftovers' => 'Reste vom Mittagessen']
    && str_contains(slot_html($zopfEntries, $d('2026-01-24'), 'lunch', 'week'), '<li class="hint-advance_prep">Vorarbeit nötig</li>'));
check('advance preparation: reminder the day before, not for leftovers',
    advance_prep_reminders(load_entries($hintDb, $d('2026-01-22'), $d('2026-01-24')), $d('2026-01-23'))
        === ['Vorarbeit für morgen Mittag: Zopf']
    && advance_prep_reminders(load_entries($hintDb, $d('2026-01-21'), $d('2026-01-23')), $d('2026-01-22')) === []);
$hintBlueprints = load_blueprints($hintDb);
check('week blueprint editor hints: freshness, and the other week blueprint before and after',
    str_contains(hints_html(blueprint_entries($hintBlueprints, 1, $d('2026-01-17')), $d('2026-01-20'), 'lunch', 'planning'),
        '<li class="hint-not_fresh_short">Zutaten evtl. verdorben</li>')
    && str_contains(hints_html(blueprint_entries($hintBlueprints, 1, $d('2026-01-17')), $d('2026-01-17'), 'lunch', 'planning'),
        '<li class="hint-leftovers">Reste vom Vorabend</li>')
    && str_contains(hints_html(blueprint_entries($hintBlueprints, 2, $d('2026-01-17')), $d('2026-01-23'), 'dinner', 'planning'),
        '<li class="hint-cook_double">Doppelte Menge für morgen Mittag</li>'));

// Re-use (FR-39). Woche 1 from Saturday 2026-01-17 (first use), Woche 2 from 2026-01-24.
$leftDb = open_db("$tmp/leftovers");
plan_current_week($leftDb);
$gulasch = create_meal($leftDb, meal_input('Gulasch', ['prep_time' => 'slow', 'shelf_life' => 'long', 'leftovers' => 'reheats_well']));
$eintopf = create_meal($leftDb, meal_input('Eintopf', ['shelf_life' => 'long', 'leftovers' => 'reheats_well']));
$salat = create_meal($leftDb, meal_input('Salat', ['shelf_life' => 'long', 'leftovers' => 'eat_fresh']));
$leftEntries = fn(): array => load_entries($leftDb, $d('2026-01-03'), $d('2026-02-06'));
$leftHints = fn(string $date, string $mealTime): array => slot_hints($leftEntries(), $d($date), $mealTime);
$leftChoice = fn(string $date, string $mealTime): ?array => reuse_choice($leftEntries(), $d($date), $mealTime);
save_blueprint_slot($leftDb, 1, 3, 'lunch', $gulasch, null);     // Mon 2026-01-19
save_blueprint_slot($leftDb, 1, 4, 'dinner', $gulasch, null);    // Tue 2026-01-20
check('leftovers: the same meal not in the slot before is cooked again, unless chosen',
    $leftHints('2026-01-19', 'lunch') === ['slow' => 'Lange Zubereitung'] && $leftHints('2026-01-20', 'dinner') === ['slow' => 'Lange Zubereitung']
    && $leftChoice('2026-01-20', 'dinner') === [1, 'Reste von Montag Mittag verwenden'] && $leftChoice('2026-01-19', 'lunch') === null);
save_blueprint_reuse($leftDb, 1, 4, 'dinner', 1);
check('leftovers chosen: hint naming the slot where it is cooked, which cooks double for it; choice to cook fresh',
    $leftHints('2026-01-20', 'dinner') === ['leftovers' => 'Reste von Montag Mittag']
    && $leftHints('2026-01-19', 'lunch') === ['cook_double' => 'Doppelte Menge für Dienstag Abend', 'slow' => 'Lange Zubereitung']
    && $leftChoice('2026-01-20', 'dinner') === [0, 'Frisch kochen']);
check('leftovers: no prep time in the day view',
    !str_contains(slot_html($leftEntries(), $d('2026-01-20'), 'dinner', 'day'), 'tag-prep_time')
    && str_contains(slot_html($leftEntries(), $d('2026-01-19'), 'lunch', 'day'), 'tag-prep_time-slow'));
save_blueprint_slot($leftDb, 1, 5, 'lunch', $gulasch, null);     // Wed 2026-01-21
save_blueprint_reuse($leftDb, 1, 5, 'lunch', 1);
save_blueprint_slot($leftDb, 1, 5, 'dinner', $gulasch, null);
$oldLeftovers = ['leftovers' => 'Reste von Montag Mittag', 'reuse_old' => 'Prüfen, ob noch frisch'];
check('leftovers of leftovers: counted from where it is cooked; more than 48 hours later: check freshness',
    $leftHints('2026-01-21', 'lunch') === ['leftovers' => 'Reste von Montag Mittag'] && $leftHints('2026-01-21', 'dinner') === $oldLeftovers
    && str_contains(slot_html($leftEntries(), $d('2026-01-21'), 'dinner', 'day'), '<li class="hint-reuse_old">Prüfen, ob noch frisch</li>')
    && str_contains(slot_html($leftEntries(), $d('2026-01-21'), 'dinner', 'week'), 'hint-reuse_old')
    && str_contains(slot_html($leftEntries(), $d('2026-01-21'), 'dinner', 'planning'), 'hint-reuse_old'));
save_blueprint_reuse($leftDb, 1, 5, 'dinner', 0);
check('the same meal in the slot before: leftovers can be switched off',
    $leftHints('2026-01-21', 'dinner') === ['slow' => 'Lange Zubereitung']
    && $leftChoice('2026-01-21', 'dinner') === [1, 'Reste von Montag Mittag verwenden']);
save_blueprint_slot($leftDb, 1, 5, 'dinner', $gulasch, null);
save_blueprint_slot($leftDb, 1, 4, 'dinner', $salat, null);
save_blueprint_slot($leftDb, 1, 4, 'dinner', $gulasch, null);
check('saving the same meal keeps the choice, another meal discards it',
    load_blueprints($leftDb)[1][5]['dinner']['reuse'] === 0 && load_blueprints($leftDb)[1][4]['dinner']['reuse'] === null);
save_blueprint_slot($leftDb, 1, 4, 'lunch', $salat, null);
save_blueprint_slot($leftDb, 1, 4, 'dinner', $salat, null);
check('a meal to eat fresh in the slot before: no leftovers, re-use only if chosen',
    slot_hints($leftEntries(), $d('2026-01-20'), 'dinner') === []
    && $leftChoice('2026-01-20', 'dinner') === [1, 'Vorbereitetes von Dienstag Mittag verwenden']);
$pizzaDough = create_meal($leftDb, meal_input('Teigpizza', ['prep_time' => 'slow', 'shelf_life' => 'long', 'leftovers' => 'eat_fresh',
    'vegetable_level' => 'side_dish']) + ['advance_prep' => true]);
save_blueprint_slot($leftDb, 1, 2, 'dinner', $pizzaDough, null);  // Sun 2026-01-18
save_blueprint_slot($leftDb, 1, 6, 'lunch', $pizzaDough, null);   // Thu 2026-01-22
$pizzaFresh = ['advance_prep' => 'Vorarbeit nötig', 'slow' => 'Lange Zubereitung', 'side_dish' => 'Gemüsebeilage kochen'];
check('re-use of a meal to eat fresh: offered for the same meal up to 7 days before',
    $leftHints('2026-01-22', 'lunch') === $pizzaFresh
    && $leftChoice('2026-01-22', 'lunch') === [1, 'Vorbereitetes von Sonntag Abend verwenden']);
save_blueprint_reuse($leftDb, 1, 6, 'lunch', 1);
check('re-use of a part (e.g. a dough): no advance preparation, long prep time or prep time tag; cooked fresh otherwise',
    $leftHints('2026-01-22', 'lunch') === ['prepared' => 'Vorbereitetes von Sonntag Abend', 'reuse_old' => 'Prüfen, ob noch frisch',
        'side_dish' => 'Gemüsebeilage kochen']
    && $leftHints('2026-01-18', 'dinner') === ['cook_double' => 'Doppelte Menge für Donnerstag Mittag'] + $pizzaFresh
    && advance_prep_reminders($leftEntries(), $d('2026-01-21')) === []
    && advance_prep_reminders($leftEntries(), $d('2026-01-17')) === ['Vorarbeit für morgen Abend: Teigpizza']
    && !str_contains(slot_html($leftEntries(), $d('2026-01-22'), 'lunch', 'day'), 'tag-prep_time')
    && str_contains(slot_html($leftEntries(), $d('2026-01-22'), 'lunch', 'week'), '<li class="hint-prepared">Vorbereitetes von Sonntag Abend</li>')
    && $leftChoice('2026-01-22', 'lunch') === [0, 'Frisch kochen']);
check('database rejects a re-use choice without a meal',
    throws(fn() => $leftDb->exec("INSERT INTO blueprint_slot VALUES (1, 7, 'lunch', NULL, 'x', 1)"), PDOException::class));
save_blueprint_slot($leftDb, 1, 1, 'lunch', $eintopf, null);     // Sat 2026-01-17 (and 2026-01-03, 2026-01-31)
save_blueprint_slot($leftDb, 2, 1, 'lunch', $eintopf, null);     // Sat 2026-01-24 (and 2026-01-10)
save_blueprint_reuse($leftDb, 2, 1, 'lunch', 1);
save_blueprint_slot($leftDb, 2, 1, 'dinner', $eintopf, null);
save_blueprint_reuse($leftDb, 2, 1, 'dinner', 1);
check('leftovers up to 7 days before, also of leftovers and from the other week blueprint',
    $leftHints('2026-01-24', 'lunch') === ['leftovers' => 'Reste von Samstag Mittag', 'reuse_old' => 'Prüfen, ob noch frisch']
    && $leftHints('2026-01-24', 'dinner') === ['leftovers' => 'Reste von Samstag Mittag', 'reuse_old' => 'Prüfen, ob noch frisch']
    && $leftHints('2026-01-17', 'lunch') === ['cook_double' => 'Doppelte Menge für Samstag Mittag']
    && str_contains(hints_html(blueprint_entries(load_blueprints($leftDb), 2, $d('2026-01-24')), $d('2026-01-24'), 'dinner', 'planning'),
        '<li class="hint-leftovers">Reste von Samstag Mittag</li>'));
save_blueprint_slot($leftDb, 2, 1, 'lunch', null, null);
check('no leftovers from more than 7 days before', $leftChoice('2026-01-24', 'dinner') === null
    && $leftHints('2026-01-24', 'dinner') === []);
save_blueprint_slot($leftDb, 2, 1, 'lunch', $eintopf, null);
save_planning_reuse($leftDb, $d('2026-01-24'), 'dinner', $eintopf, 0);
save_planning_reuse($leftDb, $d('2026-01-24'), 'dinner', $salat, 1);
check('planning: a re-use choice is saved for the meal planned, and is no change',
    $leftHints('2026-01-24', 'dinner') === [] && $leftEntries()['2026-01-24']['dinner']['changed'] === false
    && $leftEntries()['2026-01-24']['dinner']['meal_id'] === $eintopf
    && has_planning_rows($leftDb, $d('2026-01-24')) && !has_planning_rows($leftDb, $d('2026-01-17')));
save_planning_reuse($leftDb, $d('2026-01-24'), 'dinner', $eintopf, 1);
save_blueprint_reuse($leftDb, 2, 1, 'dinner', 0);
save_blueprint_reuse($leftDb, 2, 1, 'lunch', 1);
$leftSlot = fn(string $date, string $mealTime): array => $leftDb->query("SELECT meal_id, reuse FROM date_slot
    WHERE date = '$date' AND meal_time = '$mealTime' AND swap = 0")->fetch();
complete_week($leftDb, $d('2026-01-24'));
check('completing the planning keeps the choices of the planning and the week blueprint',
    $leftSlot('2026-01-24', 'dinner') === ['meal_id' => $eintopf, 'reuse' => 1]
    && $leftSlot('2026-01-24', 'lunch') === ['meal_id' => $eintopf, 'reuse' => 1]);
save_date_slot($leftDb, false, $d('2026-01-24'), 'dinner', $eintopf, null);
check('changing the slot of a date discards its re-use choice', $leftSlot('2026-01-24', 'dinner')['reuse'] === null);

// Health balance (FR-35 to FR-37)
$slot = fn(?string $proteinSource, string $childFactor = 'high_flyer', int $oilyFish = 0, string $heaviness = 'medium'): array =>
    $proteinSource === null ? EMPTY_ENTRY : ['meal' => 'x', 'protein_source' => $proteinSource, 'heaviness' => $heaviness,
        'child_factor' => $childFactor, 'oily_fish' => $oilyFish];
$heavyCheese = $slot('dairy_cheese', heaviness: 'heavy');
$balanceWeek = [$slot('meat'), $slot('meat', 'acquired_taste'), $slot('poultry'), $slot('legumes'), $slot('egg'),
    $slot('dairy_cheese', 'acquired_taste', heaviness: 'heavy'), $slot('dairy_cheese', heaviness: 'light'), $slot(null), $slot(null)];
check('health balance: the seven days of a week', count(week_slots(blueprint_entries($hintBlueprints, 1, $d('2026-01-17')), $d('2026-01-17'))) === 14);
check('health balance: every slot with a meal counts, also the same meal twice; slots without a meal are not rated',
    balance_counts($balanceWeek) === ['counts' => ['meat' => 2, 'poultry' => 1, 'oily_fish' => 0, 'lean_fish' => 0, 'legumes' => 1,
        'heavy_cheese' => 1, 'acquired_taste' => 2], 'unrated' => 2]
    && array_slice(balance_counts([$slot('fish', 'high_flyer', 1), $slot('fish'), $slot('fish'), $slot('egg')])['counts'], 2, 2)
        === ['oily_fish' => 1, 'lean_fish' => 2]);
check('health balance: rules and targets', rule_met('meat', 0) && rule_met('meat', 1) && !rule_met('meat', 2)
    && !rule_met('poultry', 0) && rule_met('poultry', 2) && !rule_met('poultry', 3) && !rule_met('legumes', 1) && rule_met('legumes', 5)
    && rule_target('meat') === 'max. 1' && rule_target('poultry') === '1–2' && rule_target('legumes') === 'mind. 2'
    && rule_met('heavy_cheese', 3) && !rule_met('heavy_cheese', 4) && rule_text('heavy_cheese', 4) === 'Schwere Käsegerichte 4 / max. 3'
    && rule_met('acquired_taste', 0) && !rule_met('acquired_taste', 3)
    && rule_target('acquired_taste') === 'max. 2' && rule_text('acquired_taste', 3) === 'Gewöhnungsbedürftig 3 / max. 2'
    && !rule_met('oily_fish', 0) && rule_met('oily_fish', 2) && !rule_met('oily_fish', 3) && rule_text('oily_fish', 0) === 'Fettreicher Fisch 0 / 1–2'
    && rule_met('lean_fish', 0) && rule_met('lean_fish', 1) && !rule_met('lean_fish', 2) && rule_text('lean_fish', 2) === 'Magerer Fisch 2 / max. 1');
$allMet = ['counts' => ['meat' => 0, 'poultry' => 1, 'oily_fish' => 1, 'lean_fish' => 1, 'legumes' => 2, 'heavy_cheese' => 3,
    'acquired_taste' => 0], 'unrated' => 0];
check('health balance: number not met; those with label, count, target and reason; the met ones with a minimum by icon and count; slots without a meal',
    str_contains($balanceHtml = balance_html(balance_counts($balanceWeek), 3), '<div class="balance"><header><h3>Ausgewogenheit</h3>'
        . '<p class="rules-not-met">3 nicht erfüllt</p></header><ul class="rules-not-met" aria-label="Nicht erfüllt">'
        . '<li><details><summary><span class="avatar tag-protein_source-meat" aria-hidden="true"></span><span>Fleisch</span>'
        . '<span><b>2</b> max. 1</span></summary><p>Viel rotes und verarbeitetes Fleisch erhöht das Risiko für Darmkrebs und '
        . 'Herz-Kreislauf-Krankheiten.</p></details></li>'
        . '<li><details><summary><span class="avatar tag-oily_fish" aria-hidden="true"></span><span>Fettreicher Fisch</span>'
        . '<span><b>0</b> 1–2</span></summary><p>' . BALANCE_RULES['oily_fish']['reason'] . '</p></details></li>'
        . '<li><details><summary><span class="avatar tag-protein_source-legumes" aria-hidden="true"></span><span>Hülsenfrüchte</span>'
        . '<span><b>1</b> mind. 2</span></summary><p>' . BALANCE_RULES['legumes']['reason'] . '</p></details></li></ul>'
        . '<ul class="rules-met" aria-label="Erfüllt"><li title="Geflügel: 1–2"><span class="avatar tag-protein_source-poultry" aria-hidden="true"></span>'
        . '<span class="visually-hidden">Geflügel</span>1</li></ul>'
        . '<p class="muted">2 Mahlzeiten ohne Gericht nicht bewertet</p></div>')
    && str_contains($allMetHtml = balance_html($allMet, 2), '<header><h2>Ausgewogenheit</h2><p class="rules-met">Alles erfüllt</p></header>'
        . '<ul class="rules-met" aria-label="Erfüllt">')
    && substr_count($allMetHtml, '<li title=') === 3 && !str_contains($allMetHtml, 'rules-not-met')
    && !str_contains(balance_html(balance_counts([$slot('fish')]), 2), 'Magerer Fisch')
    && str_contains(balance_html(balance_counts([$slot('fish'), $slot('fish')]), 2), '<span>Magerer Fisch</span><span><b>2</b> max. 1</span>')
    && str_contains(balance_html(balance_counts([$slot(null)]), 2), '<p class="muted">1 Mahlzeit ohne Gericht nicht bewertet</p>')
    && !str_contains(balance_html(balance_counts([$slot('fish')]), 2), 'nicht bewertet'));
check('health balance: warnings for each rule whose count changes and is then not met',
    balance_warnings($balanceWeek, $slot('poultry'), $slot('meat')) === ['Dann 3× Fleisch (max. 1).', 'Dann 0× Geflügel (1–2).']
    && balance_warnings($balanceWeek, $slot('legumes'), null) === ['Dann 0× Hülsenfrüchte (mind. 2).']
    && balance_warnings($balanceWeek, null, $slot('meat')) === ['Dann 3× Fleisch (max. 1).']
    && balance_warnings($balanceWeek, EMPTY_ENTRY, $slot('meat')) === ['Dann 3× Fleisch (max. 1).']
    && balance_warnings($balanceWeek, $slot('meat'), $slot('meat')) === [] && balance_warnings($balanceWeek, $slot('meat'), $slot('legumes')) === []
    && balance_warnings($balanceWeek, null, $slot('fish')) === [] && balance_warnings($balanceWeek, $slot('egg'), null) === []
    && balance_warnings($balanceWeek, null, $slot('egg', 'acquired_taste')) === ['Dann 3× Gewöhnungsbedürftig (max. 2).']
    && balance_warnings($balanceWeek, $slot('egg'), $heavyCheese) === []
    && balance_warnings([...$balanceWeek, $heavyCheese], null, $heavyCheese) === []
    && balance_warnings([...$balanceWeek, $heavyCheese, $heavyCheese], null, $heavyCheese) === ['Dann 4× Schwere Käsegerichte (max. 3).']
    && balance_warnings([...$balanceWeek, $heavyCheese, $heavyCheese], null, $slot('dairy_cheese', heaviness: 'light')) === []
    && balance_warnings([...$balanceWeek, $heavyCheese, $heavyCheese], null, $slot('meat', heaviness: 'heavy')) === ['Dann 3× Fleisch (max. 1).']
    && balance_warnings($balanceWeek, $slot('meat', 'acquired_taste'), $slot('legumes')) === []
    && balance_warnings([$slot('fish', 'high_flyer', 1)], $slot('fish', 'high_flyer', 1), $slot('fish')) === ['Dann 0× Fettreicher Fisch (1–2).']
    && balance_warnings([$slot('fish', 'high_flyer', 1)], null, $slot('fish', 'high_flyer', 1)) === []
    && balance_warnings(array_fill(0, 2, $slot('fish', 'high_flyer', 1)), null, $slot('fish', 'high_flyer', 1)) === ['Dann 3× Fettreicher Fisch (1–2).']
    && balance_warnings([$slot('fish')], null, $slot('fish')) === ['Dann 2× Magerer Fisch (max. 1).']);

// Swaps: week Saturday 2026-01-17 to Friday 2026-01-23 (first use, Woche 1), now is its Saturday noon.
putenv('MENUPLAN_NOW=2026-01-17 12:00');
$swapDb = open_db("$tmp/swaps");
plan_current_week($swapDb);
$swapMeal = fn(string $name, array $tags = []): int => create_meal($swapDb, meal_input($name, $tags));
$a = $swapMeal('A', ['leftovers' => 'reheats_well']);
$b = $swapMeal('B');
$c = $swapMeal('C');
$e = $swapMeal('E', ['leftovers' => 'reheats_well']);
save_blueprint_slot($swapDb, 1, 3, 'lunch', $a, null);      // Mon 2026-01-19
save_blueprint_slot($swapDb, 1, 3, 'dinner', null, 'Eltern kochen');
save_blueprint_slot($swapDb, 1, 5, 'lunch', $b, null);      // Wed 2026-01-21
save_blueprint_slot($swapDb, 1, 6, 'lunch', $c, null);      // Thu 2026-01-22
$entries = fn(): array => load_entries($swapDb, $d('2026-01-17'), $d('2026-01-23'));
$meals = fn(): array => array_map(fn(array $slots): array => array_map(
    fn(array $entry): string => ($entry['changed'] ? '*' : '') . ($entry['meal'] ?? $entry['note'] ?? '-'), $slots), $entries());
$mon = $d('2026-01-19');
$wed = $d('2026-01-21');
$thu = $d('2026-01-22');
check('without swaps, entries are the week blueprint', $meals()['2026-01-19'] === ['lunch' => 'A', 'dinner' => 'Eltern kochen']
    && $meals()['2026-01-18'] === ['lunch' => '-', 'dinner' => '-']);
exchange_meals($swapDb, true, [$mon, 'lunch', $a], [$wed, 'lunch', $b]);
check('exchange swaps the two meals and marks both', $meals()['2026-01-19']['lunch'] === '*B'
    && $meals()['2026-01-21']['lunch'] === '*A');
check('swaps apply to their date only, not to the week after next',
    load_entries($swapDb, $d('2026-02-02'), $d('2026-02-02'))['2026-02-02']['lunch']['meal'] === 'A');
reset_date_slot($swapDb, true, $mon, 'lunch');
check('reset restores both slots of an exchange', $meals()['2026-01-19']['lunch'] === 'A' && $meals()['2026-01-21']['lunch'] === 'B');
exchange_meals($swapDb, true, [$mon, 'lunch', $a], [$wed, 'lunch', $b]);
save_date_slot($swapDb, true, $wed, 'lunch', null, null);
check('skip without a note', $meals()['2026-01-21']['lunch'] === '*-'
    && str_contains(slot_html($entries(), $wed, 'lunch', 'week'), '<em class="skipped">Ausgelassen</em>'));
reset_date_slot($swapDb, true, $mon, 'lunch');
check('reset after the partner changed again: also restores the partner', $meals()['2026-01-19']['lunch'] === 'A'
    && $meals()['2026-01-21']['lunch'] === 'B');
exchange_meals($swapDb, true, [$mon, 'lunch', $a], [$wed, 'lunch', $b]);
save_date_slot($swapDb, true, $wed, 'lunch', null, 'Besuch');
reset_date_slot($swapDb, true, $wed, 'lunch');
check('reset of a changed partner also restores the slot still holding the exchange',
    $meals()['2026-01-19']['lunch'] === 'A' && $meals()['2026-01-21']['lunch'] === 'B');
exchange_meals($swapDb, true, [$mon, 'lunch', $a], [$wed, 'lunch', $b]);
exchange_meals($swapDb, true, [$mon, 'lunch', $b], [$thu, 'lunch', $c]);
check('chained exchanges', $meals()['2026-01-19']['lunch'] === '*C' && $meals()['2026-01-21']['lunch'] === '*A'
    && $meals()['2026-01-22']['lunch'] === '*B');
reset_date_slot($swapDb, true, $thu, 'lunch');
check('reset of a chain restores all linked slots', $meals()['2026-01-19']['lunch'] === 'A'
    && $meals()['2026-01-21']['lunch'] === 'B' && $meals()['2026-01-22']['lunch'] === 'C');
exchange_meals($swapDb, true, [$mon, 'lunch', $a], [$wed, 'lunch', $b]);
exchange_meals($swapDb, true, [$wed, 'lunch', $a], [$thu, 'lunch', $c]);
check('reset warning names all other linked slots in time order', reset_warning(reset_slots($swapDb, true, $mon, 'lunch'), $mon, 'lunch')
    === 'Setzt auch Mittwoch Mittag und Donnerstag Mittag zurück.');
reset_date_slot($swapDb, true, $mon, 'lunch');
check('reset of the first slot of a chain restores all linked slots', $meals()['2026-01-19']['lunch'] === 'A'
    && $meals()['2026-01-21']['lunch'] === 'B' && $meals()['2026-01-22']['lunch'] === 'C');
check('no reset warning for a slot without linked slots', reset_slots($swapDb, true, $mon, 'lunch') === []
    && reset_warning([[$mon, 'lunch']], $mon, 'lunch') === null);
move_meal($swapDb, true, [$mon, 'dinner'], [$thu, 'lunch', $c]);
check('move: the meal replaces the note, the other slot is empty', $meals()['2026-01-19']['dinner'] === '*C'
    && $meals()['2026-01-22']['lunch'] === '*-');
check('move: marked as moved, the other slot names where to',
    slot_html($entries(), $mon, 'dinner', 'week') === '<p class="meal-name">C <small class="swapped">verschoben</small></p>'
    && slot_html($entries(), $thu, 'lunch', 'week') === '<em class="moved">Verschoben auf Montag Abend</em>'
    && reset_warning(reset_slots($swapDb, true, $thu, 'lunch'), $thu, 'lunch') === 'Setzt auch Montag Abend zurück.');
save_date_slot($swapDb, true, $thu, 'lunch', $b, null);
check('a new meal in the emptied slot keeps the moved meal marked',
    str_contains(slot_html($entries(), $mon, 'dinner', 'week'), 'verschoben')
    && str_contains(slot_html($entries(), $thu, 'lunch', 'week'), 'getauscht')
    && reset_warning(reset_slots($swapDb, true, $mon, 'dinner'), $mon, 'dinner') === 'Setzt auch Donnerstag Mittag zurück.');
reset_date_slot($swapDb, true, $mon, 'dinner');
check('reset of a moved meal also restores the emptied slot, even after a new meal there',
    $meals()['2026-01-19']['dinner'] === 'Eltern kochen' && $meals()['2026-01-22']['lunch'] === 'C');
move_meal($swapDb, true, [$mon, 'dinner'], [$thu, 'lunch', $c]);
save_date_slot($swapDb, true, $mon, 'dinner', $a, null);
check('emptied slot without a destination once the moved meal is replaced',
    slot_html($entries(), $thu, 'lunch', 'week') === '<em class="moved">Verschoben</em>');
reset_date_slot($swapDb, true, $thu, 'lunch');
check('reset of the emptied slot restores both', $meals()['2026-01-19']['dinner'] === 'Eltern kochen'
    && $meals()['2026-01-22']['lunch'] === 'C');
putenv('MENUPLAN_NOW=2026-01-21 13:59');
check('lunch is not past before 14:00', !is_past($wed, 'lunch') && is_swappable($wed, 'lunch', false));
putenv('MENUPLAN_NOW=2026-01-21 14:00');
check('lunch is past from 14:00, dinner only from the next day', is_past($wed, 'lunch') && !is_past($wed, 'dinner')
    && is_past($d('2026-01-20'), 'dinner') && !is_past($thu, 'lunch'));
check('past slots and slots after Friday cannot be swapped', !is_swappable($wed, 'lunch', false) && is_swappable($wed, 'dinner', false)
    && is_swappable($d('2026-01-23'), 'dinner', false) && !is_swappable($d('2026-01-24'), 'lunch', false)
    && is_swappable($d('2026-01-24'), 'lunch', true) && !is_swappable($d('2026-01-31'), 'lunch', true));
putenv('MENUPLAN_NOW=2026-01-21 12:00');
exchange_meals($swapDb, true, [$wed, 'lunch', $b], [$thu, 'lunch', $c]);
putenv('MENUPLAN_NOW=2026-01-21 14:00');
reset_date_slot($swapDb, true, $thu, 'lunch');
check('reset leaves a past partner slot unchanged', $meals()['2026-01-21']['lunch'] === '*C' && $meals()['2026-01-22']['lunch'] === 'C');
reset_date_slot($swapDb, true, $wed, 'lunch');
putenv('MENUPLAN_NOW=2026-01-17 12:00');
save_date_slot($swapDb, true, $mon, 'dinner', $a, null);
$swapEntries = $entries();
check('skip with a note, meal from the list, hints follow the swapped meals',
    slot_hints($swapEntries, $mon, 'lunch') === ['cook_double' => 'Doppelte Menge für den Abend']
    && slot_hints($swapEntries, $mon, 'dinner') === ['leftovers' => 'Reste vom Mittagessen']
    && slot_html($swapEntries, $mon, 'dinner', 'week') === '<p class="meal-name">A <small class="swapped">getauscht</small></p>'
        . '<ul class="hints" aria-label="Hinweise"><li class="hint-leftovers">Reste vom Mittagessen</li></ul>');
save_date_slot($swapDb, true, $mon, 'dinner', null, 'Grosseltern');
check('skipped slot with a note shows the note', $meals()['2026-01-19']['dinner'] === '*Grosseltern'
    && slot_html($entries(), $mon, 'dinner', 'week') === '<em class="note">Grosseltern</em>');
check('swap to an unknown meal is rejected', throws(fn() => save_date_slot($swapDb, true, $mon, 'dinner', 999, null), UserError::class));
check('database rejects a note with a partner, and moved without a meal or partner', throws(fn() => $swapDb->exec(
    "INSERT INTO date_slot VALUES ('2026-01-20', 'lunch', 1, NULL, 'Notiz', '2026-01-21', 'lunch', 0)"), PDOException::class)
    && throws(fn() => $swapDb->exec("INSERT INTO date_slot VALUES ('2026-01-20', 'lunch', 1, NULL, NULL, '2026-01-21', 'lunch', 1)"),
        PDOException::class)
    && throws(fn() => $swapDb->exec("INSERT INTO date_slot VALUES ('2026-01-20', 'lunch', 1, $a, NULL, NULL, NULL, 1)"),
        PDOException::class));
save_date_slot($swapDb, true, $wed, 'dinner', $e, null);
check('meal swapped in from today on cannot be deleted',
    throws(fn() => delete_meal($swapDb, $e, $wed), UserError::class) && find_meal($swapDb, $e) !== null);
delete_meal($swapDb, $e, $thu);
check('meal only in past swaps is deleted with its swaps', find_meal($swapDb, $e) === null
    && $meals()['2026-01-21']['dinner'] === '-');

// Planning: now is Wednesday 2026-01-21. The current week (from 2026-01-17, first use) is Woche 1, the next week
// (from 2026-01-24) Woche 2.
putenv('MENUPLAN_NOW=2026-01-21 12:00');
$planDb = open_db("$tmp/planning");
$cur = $d('2026-01-17');
$sat = $d('2026-01-24');
$sun = $d('2026-01-25');
$mon2 = $d('2026-01-26');
check('without any week, every week is Woche 1 and not planned', load_week($planDb, $sat) === ['blueprint' => 1, 'planned' => false]);
plan_current_week($planDb);
check('first use: the current week is a planned Woche 1, the weeks before and after alternate',
    load_week($planDb, $cur) === ['blueprint' => 1, 'planned' => true]
    && load_week($planDb, $sat) === ['blueprint' => 2, 'planned' => false]
    && load_week($planDb, $d('2026-01-31'))['blueprint'] === 1 && load_week($planDb, $d('2026-01-10'))['blueprint'] === 2);
$planMeal = fn(string $name): int => create_meal($planDb, meal_input($name, ['shelf_life' => 'long']));
$p = $planMeal('P');
$q = $planMeal('Q');
$r = $planMeal('R');
save_blueprint_slot($planDb, 1, 5, 'lunch', $p, null);    // Wed 2026-01-21
save_blueprint_slot($planDb, 2, 1, 'lunch', $p, null);    // Sat 2026-01-24
save_blueprint_slot($planDb, 2, 1, 'dinner', $q, null);
save_blueprint_slot($planDb, 2, 3, 'lunch', $r, null);    // Mon 2026-01-26
$planEntries = fn(): array => load_entries($planDb, $cur, add_days($sat, 13));
$planMeals = fn(string $date): array => array_map(fn(array $entry): string => ($entry['changed'] ? '*' : '')
    . ($entry['meal'] ?? $entry['note'] ?? '-'), $planEntries()[$date]);
check('the first week of use follows the week blueprints, the next week its week blueprint',
    $planMeals('2026-01-21')['lunch'] === 'P' && $planMeals('2026-01-24') === ['lunch' => 'P', 'dinner' => 'Q']);
exchange_meals($planDb, false, [$sat, 'lunch', $p], [$mon2, 'lunch', $r]);
save_date_slot($planDb, false, $sat, 'dinner', null, null);
check('planning changes are marked until the week is planned',
    $planMeals('2026-01-24') === ['lunch' => '*R', 'dinner' => '*-'] && $planMeals('2026-01-26')['lunch'] === '*P'
    && slot_html($planEntries(), $sat, 'dinner', 'week') === '<em class="skipped">Ausgelassen</em>'
    && str_contains(slot_html($planEntries(), $sat, 'lunch', 'week'), 'getauscht'));
check('reset of a swap ignores planning changes', reset_slots($planDb, true, $sat, 'lunch') === []);
reset_date_slot($planDb, false, $mon2, 'lunch');
check('reset while planning restores the week blueprint, also of the linked slot',
    $planMeals('2026-01-24') === ['lunch' => 'P', 'dinner' => '*-'] && $planMeals('2026-01-26')['lunch'] === 'R');
move_meal($planDb, false, [$sat, 'dinner'], [$mon2, 'lunch', $r]);
save_blueprint_slot($planDb, 2, 2, 'lunch', $q, null);    // Sun 2026-01-25
check('unchanged slots follow the week blueprint while planning', $planMeals('2026-01-25')['lunch'] === 'Q'
    && str_contains(slot_html($planEntries(), $mon2, 'lunch', 'week'), 'Verschoben auf Samstag Abend'));
check('the other week blueprint cannot be chosen for a planned week', !choose_blueprint($planDb, $cur, 2));
check('complete planning, only once', complete_week($planDb, $sat)
    && load_week($planDb, $sat) === ['blueprint' => 2, 'planned' => true] && !complete_week($planDb, $sat));
check('planned week: changes no longer marked, an emptied slot is not planned',
    $planMeals('2026-01-24') === ['lunch' => 'P', 'dinner' => 'R'] && $planMeals('2026-01-26')['lunch'] === '-'
    && slot_html($planEntries(), $mon2, 'lunch', 'week') === '<span class="unplanned">Nicht geplant</span>'
    && slot_html($planEntries(), $sat, 'dinner', 'week') === '<p class="meal-name">R</p>');
save_blueprint_slot($planDb, 2, 2, 'lunch', null, null);
save_blueprint_slot($planDb, 2, 4, 'lunch', $q, null);    // Tue 2026-01-27, empty when completed
check('changes to the week blueprints do not affect a planned week',
    $planMeals('2026-01-25')['lunch'] === 'Q' && $planMeals('2026-01-27')['lunch'] === '-');
check('the week after a planned week takes the other week blueprint', load_week($planDb, $d('2026-01-31'))['blueprint'] === 1);
exchange_meals($planDb, true, [$sat, 'lunch', $p], [$sat, 'dinner', $r]);
check('a swap in a planned week is marked', $planMeals('2026-01-24') === ['lunch' => '*R', 'dinner' => '*P']);
reset_date_slot($planDb, true, $sat, 'dinner');
check('reset of a swap restores the planned week', $planMeals('2026-01-24') === ['lunch' => 'P', 'dinner' => 'R']);
save_blueprint_slot($planDb, 1, 5, 'lunch', null, null);
save_blueprint_slot($planDb, 2, 1, 'lunch', null, null);
try {
    delete_meal($planDb, $p, today());
    $deleteError = '';
} catch (UserError $exception) {
    $deleteError = $exception->getMessage();
}
check('a meal in a planned week from today on cannot be deleted', str_contains($deleteError, 'ab heute eingeplant'));
save_blueprint_slot($planDb, 2, 1, 'lunch', $p, null);
putenv('MENUPLAN_NOW=2026-01-28 12:00');
$next = $d('2026-01-31');
save_date_slot($planDb, false, $next, 'lunch', $q, null);
check('choosing the other week blueprint discards the planning, the weeks after alternate from it',
    choose_blueprint($planDb, $next, 2) && load_week($planDb, $next) === ['blueprint' => 2, 'planned' => false]
    && load_week($planDb, $d('2026-02-07'))['blueprint'] === 1 && $planMeals('2026-01-31')['lunch'] === 'P');
save_date_slot($planDb, false, $next, 'dinner', null, 'Besuch');
putenv('MENUPLAN_NOW=2026-01-31 08:00');
plan_current_week($planDb);
save_blueprint_slot($planDb, 2, 1, 'lunch', $r, null);
check('a week not planned by its Saturday becomes a planned week with its planning so far',
    load_week($planDb, $next) === ['blueprint' => 2, 'planned' => true]
    && $planMeals('2026-01-31') === ['lunch' => 'P', 'dinner' => 'Besuch']);
putenv('MENUPLAN_NOW');

$now = 1_000_000;
for ($i = 0; $i < 4; $i++) {
    record_login_failure($db, '1.2.3.4', $now);
}
check('4 failures do not block', !login_blocked($db, '1.2.3.4', $now));
record_login_failure($db, '1.2.3.4', $now);
check('5 failures block', login_blocked($db, '1.2.3.4', $now + 60));
check('other IPs are not blocked', !login_blocked($db, '5.6.7.8', $now));
check('block ends after 15 minutes', !login_blocked($db, '1.2.3.4', $now + 15 * 60));

// --- Backup --------------------------------------------------------------------

$backupConfig = "$tmp/backup-config.php";
file_put_contents($backupConfig, '<?php return ' . var_export(['password_hash' => 'x', 'data_dir' => "$tmp/backup"], true) . ';');

/** Runs bin/backup.php on $date and returns its exit code. */
function run_backup(string $config, string $date): int
{
    $process = proc_open([PHP_BINARY, ROOT_DIR . '/bin/backup.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes, null, ['MENUPLAN_CONFIG' => $config, 'MENUPLAN_NOW' => "$date 03:00"]);
    return proc_close($process);
}

check('backup fails without a database and does not create one',
    run_backup($backupConfig, '2026-11-01') !== 0 && !file_exists("$tmp/backup/db.sqlite"));
$backupDb = open_db("$tmp/backup");
create_meal($backupDb, meal_input('Rösti'));
$exitCodes = array_map(fn(int $day): int => run_backup($backupConfig, sprintf('2026-11-%02d', $day)), range(1, 16));
$expectedBackups = array_map(fn(int $day): string => sprintf('db-2026-11-%02d.sqlite', $day), range(3, 16));
check('daily backups keep the last 14', array_unique($exitCodes) === [0]
    && array_map('basename', glob("$tmp/backup/backups/*")) === $expectedBackups);
$backupDb->exec('BEGIN IMMEDIATE');
create_meal($backupDb, meal_input('Fondue'));
$exitCode = run_backup($backupConfig, '2026-11-16');
$backupDb->exec('COMMIT');
$copy = new PDO("sqlite:$tmp/backup/backups/db-2026-11-16.sqlite");
check('backup during a write keeps the committed data only and replaces the backup of the same day', $exitCode === 0
    && schema_version($copy) === SCHEMA_VERSION && $copy->query('SELECT name FROM meal')->fetchAll(PDO::FETCH_COLUMN) === ['Rösti']
    && array_map('basename', glob("$tmp/backup/backups/*")) === $expectedBackups);

// --- HTTP ----------------------------------------------------------------------

// Today at noon: lunch is not past yet.
$noon = now()->format('Y-m-d') . ' 12:00';
putenv("MENUPLAN_NOW=$noon");
$weekStart = week_start(today());
$config = "$tmp/config.php";
file_put_contents($config, '<?php return ' . var_export([
    'password_hash' => password_hash('test-password', PASSWORD_DEFAULT),
    'data_dir' => "$tmp/http",
], true) . ';');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', ROOT_DIR . '/public', ROOT_DIR . '/router.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', "$tmp/server.log", 'w']], $pipes, null,
    ['MENUPLAN_CONFIG' => $config, 'MENUPLAN_NOW' => $noon]);
register_shutdown_function(fn() => proc_terminate($server));
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100_000);
}

$cookies = [];

/** @return array{status: int, headers: array<string, list<string>>, body: string} */
function request(string $method, string $path, array $post = []): array
{
    global $cookies, $port;
    $headers = ['Cookie: ' . http_build_query($cookies, '', '; ')];
    if ($method === 'POST') {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => $headers, 'content' => http_build_query($post),
        'ignore_errors' => true, 'follow_location' => 0,
    ]]);
    $body = file_get_contents("http://127.0.0.1:$port$path", false, $context);
    $raw = http_get_last_response_headers();
    $result = ['status' => (int)explode(' ', $raw[0])[1], 'headers' => [], 'body' => $body];
    foreach (array_slice($raw, 1) as $line) {
        [$name, $value] = explode(':', $line, 2);
        $result['headers'][strtolower($name)][] = trim($value);
    }
    foreach ($result['headers']['set-cookie'] ?? [] as $cookie) {
        [$name, $value] = explode('=', explode(';', $cookie)[0], 2);
        if ($value === '' || $value === 'deleted') {
            unset($cookies[$name]);
        } else {
            $cookies[$name] = $value;
        }
    }
    return $result;
}

function header_value(array $response, string $name): string
{
    return implode("\n", $response['headers'][$name] ?? []);
}

function csrf(string $path): string
{
    preg_match('/name="csrf" value="([0-9a-f]{64})"/', request('GET', $path)['body'], $match);
    return $match[1] ?? '';
}

function redirects_to(array $response, string $location): bool
{
    return $response['status'] === 303 && header_value($response, 'location') === $location;
}

check('dev server started', @fsockopen('127.0.0.1', $port) !== false);

check('pages require login', redirects_to(request('GET', '/'), '/login'));
check('unknown pages require login too', redirects_to(request('GET', '/nope'), '/login'));
$login = request('GET', '/login');
check('login page shown', $login['status'] === 200 && str_contains($login['body'], 'type="password"'));
check('CSP header without inline scripts or external scripts',
    str_contains(header_value($login, 'content-security-policy'), "script-src 'self';"));
check('nosniff, referrer and HSTS headers', header_value($login, 'x-content-type-options') === 'nosniff'
    && header_value($login, 'referrer-policy') === 'same-origin'
    && str_contains(header_value($login, 'strict-transport-security'), 'max-age='));
check('session cookie is HttpOnly, SameSite=Lax, 180 days', (bool)preg_match(
    '/^menuplan=.*Max-Age=15552000.*HttpOnly; SameSite=Lax/', header_value($login, 'set-cookie')));

check('POST without CSRF token is rejected', request('POST', '/login', ['password' => 'test-password'])['status'] === 400);
check('wrong password redirects to login',
    redirects_to(request('POST', '/login', ['csrf' => csrf('/login'), 'password' => 'wrong']), '/login'));
check('wrong password message shown', str_contains(request('GET', '/login')['body'], 'Falsches Passwort.'));
$sessionBefore = $cookies['menuplan'];
check('login with correct password',
    redirects_to(request('POST', '/login', ['csrf' => csrf('/login'), 'password' => 'test-password']), '/'));
check('session ID changes on login', $cookies['menuplan'] !== $sessionBefore);
check('login page redirects when logged in', redirects_to(request('GET', '/login'), '/'));

$day = request('GET', '/');
$otherDay = request('GET', '/?date=2026-12-24')['body'];
check('day view shows today in Woche 1', $day['status'] === 200
    && str_contains($day['body'], '<p class="relative-day">Heute</p>')
    && str_contains($day['body'], '<h1>' . weekday(today()) . '</h1>')
    && str_contains($day['body'], format_date(today()) . ' · Woche 1'));
$nextWeekDay = request('GET', '/?date=' . add_days(today(), 7)->format('Y-m-d'))['body'];
check('empty slots shown as not planned, without a link',
    substr_count($day['body'], '<span class="unplanned">Nicht geplant</span>') === 2 && !str_contains($day['body'], 'href="/week-blueprints')
    && substr_count($nextWeekDay, '<span class="unplanned">Nicht geplant</span>') === 2);
check('the next week, not planned yet, is marked with a link to Planen, the current week not',
    str_contains($nextWeekDay, '<p class="planning-open">Planung offen · <a href="/planning">Planen</a></p>')
    && !str_contains($day['body'], 'planning-open')
    && str_contains(request('GET', '/?date=' . add_days(today(), 14)->format('Y-m-d'))['body'], '<p class="planning-open">Planung offen</p>'));
check('today button and current menu item swap on other days',
    !str_contains($day['body'], 'class="current">Heute</a>') && str_contains($day['body'], 'href="/" aria-current="page"')
    && str_contains($otherDay, 'class="current">Heute</a>') && !str_contains($otherDay, 'aria-current="page"'));
check('CSS and JS URLs change with the file', str_contains($day['body'],
    'href="/assets/app.css?v=' . filemtime(ROOT_DIR . '/public/assets/app.css') . '"')
    && str_contains($day['body'], 'src="/assets/app.js?v=' . filemtime(ROOT_DIR . '/public/assets/app.js') . '"'));
check('session cookie renewed on each request', str_contains(header_value($day, 'set-cookie'), 'Max-Age=15552000'));
check('previous/next day links (swipe targets)',
    str_contains($day['body'], 'href="/?date=' . add_days(today(), -1)->format('Y-m-d') . '" rel="prev"')
    && str_contains($day['body'], 'href="/?date=' . add_days(today(), 1)->format('Y-m-d') . '" rel="next"'));
check('invalid date redirects to today', redirects_to(request('GET', '/?date=2026-02-30'), '/'));
check('other days can be shown', str_contains($otherDay, '<h1>Donnerstag</h1>')
    && str_contains($otherDay, '24. Dezember 2026 · Woche') && !str_contains($otherDay, 'relative-day'));
check('tomorrow and yesterday are labelled',
    str_contains(request('GET', '/?date=' . add_days(today(), 1)->format('Y-m-d'))['body'], '<p class="relative-day">Morgen</p>')
    && str_contains(request('GET', '/?date=' . add_days(today(), -1)->format('Y-m-d'))['body'], '<p class="relative-day">Gestern</p>'));

// The first week of use is Woche 1 and follows the week blueprints.
$blueprintDay = week_day(today());
$token = csrf('/week-blueprints');
$newMealUrl = '/meals/new?'
    . http_build_query(['name' => 'Rösti <script>x</script>', 'blueprint' => 1, 'day' => $blueprintDay, 'meal_time' => 'lunch']);
check('unknown meal name in a week blueprint leads to the new meal form', redirects_to(request('POST', '/week-blueprints/slot', [
    'csrf' => $token, 'blueprint' => 1, 'day' => $blueprintDay, 'meal_time' => 'lunch', 'type' => 'meal',
    'text' => ' Rösti <script>x</script> ']), $newMealUrl));
$form = request('GET', $newMealUrl);
check('new meal form has the name (HTML-escaped), the slot and all tag values', $form['status'] === 200
    && str_contains($form['body'], 'value="Rösti &lt;script&gt;x&lt;/script&gt;"')
    && str_contains($form['body'], 'name="day" value="' . $blueprintDay . '"')
    && str_contains($form['body'], weekday(today()) . ' (Woche 1), Mittagessen')
    && substr_count($form['body'], 'type="radio"') === array_sum(array_map(fn(array $d): int => count($d['values']), MEAL_TAGS)));
check('new meal form: no value preselected, advance preparation off and in the prep time group', !str_contains($form['body'], 'checked')
    && (bool)preg_match('~<legend>\s*Zubereitungszeit\s*</legend>(?:(?!</fieldset>).)*'
        . '<input type="checkbox" role="switch" name="advance_prep" value="1" >~s', $form['body']));
check('new meal form with an invalid slot is rejected',
    request('GET', '/meals/new?blueprint=3&day=1&meal_time=lunch')['status'] === 400
    && request('GET', '/meals/new?blueprint=1&day=8&meal_time=lunch')['status'] === 400);
check('slot stays empty until the meal is saved', substr_count(request('GET', '/')['body'], 'Nicht geplant') === 2);
$roesti = meal_input('Rösti <script>x</script>', ['prep_time' => 'slow', 'vegetable_level' => 'side_dish', 'shelf_life' => 'long']);
$incomplete = $roesti;
unset($incomplete['heaviness']);
$response = request('POST', '/meals/new', ['csrf' => $token, 'blueprint' => 1, 'day' => $blueprintDay, 'meal_time' => 'lunch'] + $incomplete);
check('missing tag: form shown again with the error and the entered values', $response['status'] === 422
    && str_contains($response['body'], 'Wähle bei jeder Eigenschaft einen Wert.')
    && str_contains($response['body'], 'value="Rösti &lt;script&gt;x&lt;/script&gt;"')
    && preg_match('/value="slow" required\s+checked>/', $response['body'])
    && str_contains($response['body'], 'name="meal_time" value="lunch"'));
check('saving the new meal fills the slot', redirects_to(request('POST', '/meals/new',
    ['csrf' => $token, 'blueprint' => 1, 'day' => $blueprintDay, 'meal_time' => 'lunch'] + $roesti), "/week-blueprints#slot-1-$blueprintDay-lunch"));
$day = request('GET', '/');
check('day view shows the meal (HTML-escaped) with tags and hints',
    str_contains($day['body'], '<p class="meal-name">Rösti &lt;script&gt;x&lt;/script&gt;</p><span class="tags"')
    && str_contains($day['body'], '<ul class="hints" aria-label="Hinweise"><li class="hint-side_dish">Gemüsebeilage kochen</li></ul>')
    && !str_contains($day['body'], '<script>x'));
request('POST', '/week-blueprints/slot', ['csrf' => $token, 'blueprint' => 1, 'day' => $blueprintDay, 'meal_time' => 'dinner',
    'type' => 'note', 'text' => 'Eltern kochen']);
$week = request('GET', '/week');
check('week view shows the note and the meal', str_contains($week['body'], '<em class="note">Eltern kochen</em>')
    && str_contains($week['body'], 'Rösti &lt;script&gt;'));
check('week view shows Woche 1 and the dates from Saturday to Friday',
    str_contains($week['body'], '<h1>Woche 1 · ' . format_week_dates($weekStart) . '</h1>')
    && (bool)preg_match('~Samstag.*Sonntag.*Montag.*Dienstag.*Mittwoch.*Donnerstag.*Freitag~s', $week['body'])
    && !str_contains($week['body'], 'planning-open'));
check('week view highlights today', substr_count($week['body'], 'aria-current="date"') === 1);
check('week view shows hints but no tags', str_contains($week['body'], '<li class="hint-slow">Lange Zubereitung</li>')
    && !str_contains($week['body'], 'class="tags"'));
check('this week button only in other weeks', !str_contains($week['body'], 'Diese Woche</a>')
    && str_contains(request('GET', '/week?date=' . add_days($weekStart, 7)->format('Y-m-d'))['body'], 'Diese Woche</a>'));
$nextWeek = request('GET', '/week?date=' . add_days($weekStart, 7)->format('Y-m-d'))['body'];
check('next week is Woche 2, not planned yet', str_contains($nextWeek, '<h1>Woche 2 · ')
    && str_contains($nextWeek, '<p class="planning-open">Planung offen · <a href="/planning">Planen</a></p>'));
check('week after next is Woche 1 again',
    str_contains(request('GET', '/week?date=' . add_days($weekStart, 14)->format('Y-m-d'))['body'], '<h1>Woche 1 · '));

request('POST', '/week-blueprints/slot', ['csrf' => $token, 'blueprint' => 2, 'day' => 7, 'meal_time' => 'dinner',
    'type' => 'note', 'text' => 'Auswärts']);
$blueprints = request('GET', '/week-blueprints');
check('week blueprint editor has 28 slot forms, Saturday first, under the Planen tab',
    substr_count($blueprints['body'], 'action="/week-blueprints/slot"') === 28
    && (bool)preg_match('~id="woche-1">.*?<h3>Samstag</h3>.*?<h3>Freitag</h3>.*?id="woche-2"~s', $blueprints['body'])
    && str_contains($blueprints['body'], 'href="/planning" aria-current="page"'));
check('week blueprint editor suggests meals', str_contains($blueprints['body'], '<option value="Rösti &lt;script&gt;'));
check('week blueprint editor shows saved message at the slot', (bool)preg_match(
    '/id="slot-2-7-dinner".*?value="Auswärts".*?Gespeichert\..*?<\/form>/s', $blueprints['body']));
check('saved message is shown only once', !str_contains(request('GET', '/week-blueprints')['body'], 'Gespeichert.'));
check('invalid slot is rejected', request('POST', '/week-blueprints/slot', ['csrf' => $token, 'blueprint' => 3, 'day' => 1,
    'meal_time' => 'lunch', 'type' => 'meal', 'text' => 'x'])['status'] === 400);
check('slot POST with wrong CSRF token is rejected', request('POST', '/week-blueprints/slot', ['csrf' => str_repeat('0', 64),
    'blueprint' => 1, 'day' => 1, 'meal_time' => 'lunch', 'type' => 'meal', 'text' => 'x'])['status'] === 400);

$response = request('POST', '/meals/new', ['csrf' => $token] + meal_input('Spaghetti'));
check('new meal without a slot goes to the meal list',
    $response['status'] === 303 && preg_match('~^/meals#meal-\d+$~', header_value($response, 'location')));
check('existing meal name (any case) is saved directly', redirects_to(request('POST', '/week-blueprints/slot', ['csrf' => $token,
    'blueprint' => 2, 'day' => 2, 'meal_time' => 'lunch', 'type' => 'meal', 'text' => 'SPAGHETTI']), '/week-blueprints#slot-2-2-lunch')
    && preg_match('/id="slot-2-2-lunch".*?value="Spaghetti"/s', request('GET', '/week-blueprints')['body']));
request('POST', '/week-blueprints/slot', ['csrf' => $token, 'blueprint' => 2, 'day' => 2, 'meal_time' => 'lunch', 'type' => 'meal', 'text' => '']);
$meals = request('GET', '/meals');
preg_match_all('~href="/meals/edit\?id=(\d+)"~', $meals['body'], $match);
check('meal list links both meals and shows their uses', $meals['status'] === 200 && count($match[1]) === 2
    && str_contains($meals['body'], '1× in Vorlagen') && str_contains($meals['body'], 'Nicht in Vorlagen')
    && substr_count($meals['body'], '<span class="tags"') === 2
    && str_contains($meals['body'], 'href="/meals/new"'));
[$roestiId, $spaghettiId] = $match[1];
$edit = request('GET', "/meals/edit?id=$roestiId");
check('edit form shows the saved tags, no delete button for a used meal', $edit['status'] === 200
    && preg_match('/value="slow" required\s+checked>/', $edit['body']) && !str_contains($edit['body'], 'action="/meals/delete"'));
check('edit form of an unused meal has a delete button',
    str_contains(request('GET', "/meals/edit?id=$spaghettiId")['body'], 'action="/meals/delete"'));
check('unknown meal returns 404', request('GET', '/meals/edit?id=999')['status'] === 404
    && request('GET', '/meals/edit?id=x')['status'] === 404);
$response = request('POST', '/meals/edit', ['csrf' => $token, 'id' => $roestiId] + meal_input('SPAGHETTI'));
check('rename to an existing name: error in the form with the entered name', $response['status'] === 422
    && str_contains($response['body'], 'Es gibt bereits ein Gericht mit diesem Namen.')
    && str_contains($response['body'], 'value="SPAGHETTI"'));
check('save name and tags', redirects_to(request('POST', '/meals/edit', ['csrf' => $token, 'id' => $roestiId]
    + meal_input('Rösti', ['vegetable_level' => 'raw_veggies_needed', 'shelf_life' => 'long'])), "/meals#meal-$roestiId"));
check('saved message shown at the meal',
    (bool)preg_match("/id=\"meal-$roestiId\".*?Gespeichert\..*?<\/li>/s", request('GET', '/meals')['body']));
$day = request('GET', '/')['body'];
check('day view shows the new name and hints', str_contains($day, '<p class="meal-name">Rösti</p>')
    && str_contains($day, '<ul class="hints" aria-label="Hinweise"><li class="hint-raw_veggies_needed">Rohkost dazu</li></ul>'));
check('used meal cannot be deleted',
    redirects_to(request('POST', '/meals/delete', ['csrf' => $token, 'id' => $roestiId]), "/meals/edit?id=$roestiId")
    && str_contains(request('GET', "/meals/edit?id=$roestiId")['body'], 'kann nicht gelöscht werden'));
check('unused meal can be deleted', redirects_to(request('POST', '/meals/delete', ['csrf' => $token,
    'id' => $spaghettiId]), '/meals') && !str_contains(request('GET', '/meals')['body'], 'Spaghetti'));

// Ingredients and recipe link (FR-27 to FR-30). Rösti is today's lunch.
$roestiInput = ['csrf' => $token, 'id' => $roestiId] + meal_input('Rösti', ['vegetable_level' => 'raw_veggies_needed', 'shelf_life' => 'long']);
$edit = request('GET', "/meals/edit?id=$roestiId")['body'];
check('meal form: recipe link, one empty ingredient row, a row template, + Zutat hidden without JavaScript',
    str_contains($edit, 'name="recipe_url"') && substr_count($edit, 'name="ingredient_name[]"') === 2
    && str_contains($edit, '<template id="ingredient-row">') && str_contains($edit, 'class="secondary outline add-ingredient" hidden>')
    && substr_count($edit, '<option value="fruit_vegetables">Früchte &amp; Gemüse</option>') === 2);
check('meal list marks meals without ingredients', str_contains(request('GET', '/meals')['body'], 'Keine Zutaten'));
$response = request('POST', '/meals/edit', $roestiInput + ['recipe_url' => 'javascript:alert(1)',
    'ingredient_name' => ['Kartoffeln'], 'ingredient_category' => ['fruit_vegetables']]);
check('recipe link without http(s) is rejected, entered ingredients kept', $response['status'] === 422
    && str_contains($response['body'], 'mit https:// beginnt') && str_contains($response['body'], 'value="Kartoffeln"')
    && str_contains($response['body'], '<option value="fruit_vegetables" selected>'));
$response = request('POST', '/meals/edit', $roestiInput + ['ingredient_name' => ['Kartoffeln', 'Butter'],
    'ingredient_category' => ['fruit_vegetables', '']]);
check('new ingredient without a category is rejected', $response['status'] === 422
    && str_contains($response['body'], 'Wähle eine Kategorie für «Butter».'));
check('save ingredients and recipe link', redirects_to(request('POST', '/meals/edit', $roestiInput + [
    'recipe_url' => ' https://example.com/rösti?a=1&b=2 ', 'ingredient_name' => ['Kartoffeln', '', 'Butter <b>', 'kartoffeln'],
    'ingredient_category' => ['fruit_vegetables', '', 'dairy_eggs_ready_meals', 'other']]), "/meals#meal-$roestiId"));
$edit = request('GET', "/meals/edit?id=$roestiId")['body'];
check('edit form shows the saved ingredients with their category, suggestions and the recipe link',
    substr_count($edit, 'name="ingredient_name[]"') === 4
    && (bool)preg_match('~value="Kartoffeln".*?<option value="fruit_vegetables" selected>.*?value="Butter &lt;b&gt;".*?'
        . '<option value="dairy_eggs_ready_meals" selected>~s', $edit)
    && str_contains($edit, 'value="https://example.com/rösti?a=1&amp;b=2"') && str_contains($edit, '<option value="Butter &lt;b&gt;" data-category="dairy_eggs_ready_meals"></option>'));
check('meal list: no mark once a meal has ingredients', !str_contains(request('GET', '/meals')['body'], 'Keine Zutaten'));
$today = request('GET', '/')['body'];
check('day view: the next meal to cook shows ingredients button and recipe link (new tab), not in the ⋯ menu',
    (bool)preg_match('~<div class="slot-actions">\s*'
    . '<button type="button" class="ingredients" popovertarget="ingredients-lunch">Zutaten</button>\s*'
    . '<a href="https://example.com/rösti\?a=1&amp;b=2" class="recipe" target="_blank" rel="noopener noreferrer">Rezept</a>\s*'
    . '</div>\s*<details class="slot-menu">\s*<summary aria-label="Mehr zum Mittagessen"></summary>\s*<div class="slot-actions">\s*'
    . '<a href="[^"]*" class="swap">~', $today) && substr_count($today, 'class="recipe"') === 1);
check('day view: ingredients popup grouped by category', (bool)preg_match('~</details>\s*'
    . '<div id="ingredients-lunch" class="ingredients-popup" popover>\s*<h3>Zutaten für Rösti</h3>\s*'
    . '<h4>Früchte &amp; Gemüse</h4>\s*<ul>\s*<li>Kartoffeln</li>\s*</ul>\s*'
    . '<h4>Milchprodukte, Eier &amp; frische Fertiggerichte</h4>\s*<ul>\s*<li>Butter &lt;b&gt;</li>\s*</ul>\s*'
    . '<button type="button" popovertarget="ingredients-lunch" popovertargetaction="hide">Schliessen</button>~', $today));
request('POST', '/meals/new', ['csrf' => $token] + meal_input('Salat'));
$listOf = fn(string $ingredient): string => strstr(request('GET', swap_url('/swap', today(), 'lunch') . '&ingredient=' . urlencode($ingredient))['body'], '<section id="liste">');
check('meal list filtered by ingredient, unknown ingredient ignored',
    str_contains($listOf('Kartoffeln'), '<strong>Rösti</strong>') && !str_contains($listOf('Kartoffeln'), '<strong>Salat</strong>')
    && str_contains($listOf('Kartoffeln'), '<option value="Kartoffeln" selected>Kartoffeln</option>')
    && str_contains($listOf('Kartoffeln'), '<option value="Butter &lt;b&gt;">Butter &lt;b&gt;</option>')
    && str_contains($listOf('Unbekannt'), '<strong>Salat</strong>') && !str_contains($listOf('Unbekannt'), ' selected>')
    && str_contains($listOf('kartoffeln'), '<strong>Salat</strong>'));
preg_match('~href="/meals/edit\?id=(\d+)">(?:(?!</a>).)*<strong>Salat~s', request('GET', '/meals')['body'], $match);
request('POST', '/meals/delete', ['csrf' => $token, 'id' => $match[1] ?? '0']);
check('meal for the ingredient filter deleted again', !str_contains(request('GET', '/meals')['body'], 'Salat'));
$laterDay = request('GET', '/?date=' . add_days(today(), 14)->format('Y-m-d'))['body'];
check('day view: slot that cannot be changed has a ⋯ menu with ingredients and recipe link only',
    substr_count($laterDay, '<details class="slot-menu">') === 1 && str_contains($laterDay, 'popovertarget="ingredients-lunch"') && str_contains($laterDay, '<li>Kartoffeln</li>')
    && str_contains($laterDay, 'class="recipe"') && !str_contains($laterDay, 'class="swap"') && !str_contains($laterDay, 'class="skip"'));
$groceries = request('GET', '/grocery-list');
check('grocery list of the current week (planned), linked from the week view', $groceries['status'] === 200
    && str_contains(request('GET', '/week')['body'], '<a href="' . e(grocery_list_url($weekStart)) . '">Einkaufsliste</a>')
    && (bool)preg_match('~<h2>Früchte &amp; Gemüse</h2>.*?value="kartoffeln".*?Kartoffeln <small>Rösti</small>.*?'
        . '<h2>Milchprodukte, Eier &amp; frische Fertiggerichte</h2>.*?Butter &lt;b&gt; <small>Rösti</small>~s', $groceries['body'])
    && str_contains($groceries['body'], 'data-week="' . $weekStart->format('Y-m-d') . '"')
    && str_contains($groceries['body'], 'href="/week" aria-current="page"'));

// Today: lunch Rösti (plan), dinner note "Eltern kochen" (plan).
$todayKey = today()->format('Y-m-d');
$slotInput = fn(string $mealTime, string $date = ''): array => ['csrf' => $token, 'date' => $date ?: $todayKey, 'meal_time' => $mealTime];
$swapUrl = fn(string $path, string $mealTime, string $date = ''): string => $path . '?' . http_build_query(['date' => $date ?: $todayKey, 'meal_time' => $mealTime]);
$day = request('GET', '/')['body'];
check('day view: meal slot can be changed or skipped, note slot only changed',
    substr_count($day, '<details class="slot-menu">') === 2 && str_contains($day, '<summary aria-label="Mehr zum Mittagessen">')
    && !str_contains($day, ' past') && str_contains($day, 'href="' . e($swapUrl('/swap', 'lunch')) . '" class="swap">Anderes Gericht</a>')
    && str_contains($day, 'href="' . e($swapUrl('/swap/skip', 'lunch')) . '" class="skip">Auslassen</a>')
    && str_contains($day, 'href="' . e($swapUrl('/swap', 'dinner')) . '" class="swap">Gericht planen</a>')
    && !str_contains($day, e($swapUrl('/swap/skip', 'dinner'))) && !str_contains($day, 'Zurücksetzen'));
$yesterday = add_days(today(), -1)->format('Y-m-d');
$yesterdayView = request('GET', "/?date=$yesterday")['body'];
check('past meal times shown as past', substr_count($yesterdayView, '<article class="meal-time lunch past">') === 1
    && substr_count($yesterdayView, '<span class="visually-hidden"> (vorbei)</span>') === 2);
check('week view: meal times before today are past', substr_count(request('GET', '/week')['body'], ' past">')
    === 2 * (week_day(today()) - 1));
check('no swap actions on past dates or in the next week while it is not planned', !str_contains($yesterdayView, 'slot-actions')
    && !str_contains(request('GET', '/?date=' . add_days(today(), 7)->format('Y-m-d'))['body'], 'slot-actions'));
check('swap page for a past date: back to the day with a message',
    redirects_to(request('GET', $swapUrl('/swap', 'lunch', $yesterday)), "/?date=$yesterday")
    && str_contains(request('GET', "/?date=$yesterday")['body'], 'Diese Mahlzeit kannst du hier nicht ändern.'));
check('swap page with an invalid slot is rejected', request('GET', '/swap?date=x&meal_time=lunch')['status'] === 400
    && request('GET', $swapUrl('/swap', 'brunch'))['status'] === 400
    && request('POST', '/swap/reset', $slotInput('brunch'))['status'] === 400);
$response = request('GET', $swapUrl('/meals/new', 'dinner'));
check('new meal form from the swap page names the date', $response['status'] === 200
    && str_contains($response['body'], 'Nach dem Speichern wird es eingetragen: ' . format_short_date(today()) . ', Abendessen.')
    && str_contains($response['body'], 'name="date" value="' . $todayKey . '"')
    && str_contains($response['body'], 'href="' . e($swapUrl('/swap', 'dinner')) . '"'));
check('saving the new meal swaps it in', redirects_to(request('POST', '/meals/new', $slotInput('dinner')
    + meal_input('Pasta', ['protein_source' => 'fish', 'shelf_life' => 'long'])), "/?date=$todayKey"));
$day = request('GET', "/?date=$todayKey")['body'];
check('day view: swapped meal marked, reset possible', str_contains($day, 'Getauscht.')
    && str_contains($day, '<p class="meal-name">Pasta <small class="swapped">getauscht</small></p>')
    && substr_count($day, 'action="/swap/reset"') === 1 && str_contains($day, 'Eltern kochen') === false);
check('week view shows the swapped meal', str_contains(request('GET', '/week')['body'],
    '<p class="meal-name">Pasta <small class="swapped">getauscht</small></p>'));
// Rösti keeps only briefly from now on: replacing or skipping it warns (FR-20).
request('POST', '/meals/edit', ['csrf' => $token, 'id' => $roestiId] + meal_input('Rösti', ['shelf_life' => 'short']));
$swap = request('GET', $swapUrl('/swap', 'lunch'));
check('swap page: partner this week, meal list, warning for unused ingredients', $swap['status'] === 200
    && str_contains($swap['body'], 'name="partner_meal_time" value="dinner"') && str_contains($swap['body'], '<strong>Pasta</strong>')
    && substr_count($swap['body'], 'name="meal_id"') === 2 && substr_count($swap['body'], '<span class="tags"') === 3
    && !preg_match('~<button(?:(?!</button>).)*<(?:ul|li|div|p)\b~s', $swap['body'])
    && str_contains($swap['body'], 'Die Zutaten für Rösti bleiben übrig und halten nur wenige Tage.')
    && str_contains($swap['body'], 'href="' . e($swapUrl('/meals/new', 'lunch')) . '"'));
$filtered = request('GET', $swapUrl('/swap', 'lunch') . '&protein_source=fish&prep_time=x')['body'];
check('meal list filter (invalid values ignored)', substr_count($filtered, 'name="meal_id"') === 1
    && str_contains($filtered, '<option value="fish" selected>') && str_contains($filtered, '<strong>Pasta</strong>')
    && substr_count(request('GET', $swapUrl('/swap', 'lunch') . '&prep_time=slow&protein_source=fish')['body'], 'name="meal_id"') === 0);
check('exchange the two meals of today', redirects_to(request('POST', '/swap/exchange', $slotInput('lunch')
    + ['partner_date' => $todayKey, 'partner_meal_time' => 'dinner']), "/?date=$todayKey"));
$day = request('GET', '/')['body'];
check('day view after the exchange', (bool)preg_match('~Mittagessen.*Pasta <small class="swapped">.*Abendessen.*Rösti <small class="swapped">~s', $day)
    && substr_count($day, 'action="/swap/reset"') === 2);
check('exchange with the same meal is rejected', redirects_to(request('POST', '/swap/exchange', $slotInput('lunch')
    + ['partner_date' => $todayKey, 'partner_meal_time' => 'lunch']), $swapUrl('/swap', 'lunch'))
    && str_contains(request('GET', $swapUrl('/swap', 'lunch'))['body'], 'Der Plan hat sich inzwischen geändert.'));
check('reset restores the plan of both slots', redirects_to(request('POST', '/swap/reset', $slotInput('dinner')), "/?date=$todayKey")
    && !str_contains($day = request('GET', '/')['body'], 'getauscht') && str_contains($day, 'Eltern kochen')
    && str_contains($day, '<p class="meal-name">Rösti</p>'));
$swap = request('GET', $swapUrl('/swap', 'dinner'))['body'];
check('swap page of a note slot: plan a meal by moving it here', str_contains($swap, '<h1>Gericht planen</h1>')
    && str_contains($swap, '<h2>Gericht verschieben</h2>') && !str_contains($swap, 'Gericht tauschen')
    && substr_count($swap, 'action="/swap/move"') === 1 && str_contains($swap, 'name="partner_meal_time" value="lunch"'));
check('move a meal to the note slot', redirects_to(request('POST', '/swap/move', $slotInput('dinner')
    + ['partner_date' => $todayKey, 'partner_meal_time' => 'lunch']), "/?date=$todayKey"));
$day = request('GET', '/')['body'];
$weekday = weekday(today());
check('day view after the move: moved meal, emptied slot, reset warnings', str_contains($day, 'Verschoben.')
    && (bool)preg_match('~Mittagessen.*<em class="moved">Verschoben auf ' . $weekday . ' Abend</em>.*Gericht planen.*'
        . 'Setzt auch ' . $weekday . ' Abend zurück\..*Abendessen.*Rösti <small class="swapped">verschoben</small>.*'
        . 'Setzt auch ' . $weekday . ' Mittag zurück\.~s', $day)
    && !str_contains($day, 'Eltern kochen'));
check('move to a slot with a meal is rejected', redirects_to(request('POST', '/swap/move', $slotInput('dinner')
    + ['partner_date' => $todayKey, 'partner_meal_time' => 'lunch']), $swapUrl('/swap', 'dinner'))
    && str_contains(request('GET', $swapUrl('/swap', 'dinner'))['body'], 'Der Plan hat sich inzwischen geändert.'));
check('move with an invalid partner is rejected', request('POST', '/swap/move', $slotInput('lunch')
    + ['partner_date' => $todayKey, 'partner_meal_time' => 'brunch'])['status'] === 400);
request('POST', '/swap/reset', $slotInput('lunch'));
check('reset of the emptied slot restores both', !str_contains($day = request('GET', '/')['body'], 'verschoben')
    && str_contains($day, 'Eltern kochen') && str_contains($day, '<p class="meal-name">Rösti</p>'));
$skip = request('GET', $swapUrl('/swap/skip', 'lunch'));
check('skip page shows the meal, the warning and a note field', $skip['status'] === 200
    && str_contains($skip['body'], 'Rösti') && str_contains($skip['body'], 'bleiben übrig') && str_contains($skip['body'], 'name="note"'));
check('skip page for a slot without a meal goes back to the day', redirects_to(request('GET', $swapUrl('/swap/skip', 'dinner')), "/?date=$todayKey"));
request('POST', '/swap/skip', $slotInput('lunch') + ['note' => ' Besuch <b>bei</b>  Grosseltern ']);
$day = request('GET', '/')['body'];
check('skip with a note (HTML-escaped)', str_contains($day, 'Ausgelassen.')
    && str_contains($day, '<em class="note">Besuch &lt;b&gt;bei&lt;/b&gt; Grosseltern</em>') && !str_contains($day, 'meal-name'));
request('POST', '/swap/skip', $slotInput('dinner') + ['note' => '']);
check('skip without a note', str_contains(request('GET', '/')['body'], '<em class="skipped">Ausgelassen</em>'));
check('skip with a too long note is rejected', redirects_to(request('POST', '/swap/skip', $slotInput('dinner')
    + ['note' => str_repeat('x', 101)]), $swapUrl('/swap/skip', 'dinner')));
check('swap to an unknown meal shows an error', redirects_to(request('POST', '/swap/meal', $slotInput('dinner') + ['meal_id' => 999]),
    "/?date=$todayKey") && str_contains(request('GET', '/')['body'], 'Dieses Gericht gibt es nicht mehr.'));
preg_match('~href="/meals/edit\?id=(\d+)">\s*<span class="avatar[^"]*"[^>]*></span>\s*<span>\s*<span class="meal-list-head">\s*<strong>Pasta~',
    request('GET', '/meals')['body'], $match);
$pastaId = $match[1] ?? '0';
request('POST', '/swap/meal', $slotInput('dinner') + ['meal_id' => $pastaId]);
request('POST', '/meals/edit', ['csrf' => $token, 'id' => $pastaId] + meal_input('Pasta', ['protein_source' => 'fish', 'shelf_life' => 'long'])
    + ['recipe_url' => 'https://example.com/pasta']);
check('day view: the next meal to cook skips slots without a meal', (bool)preg_match('~<em class="note">Besuch.*?<details class="slot-menu">'
    . '.*?<div class="slot-actions">\s*<a href="https://example.com/pasta" class="recipe"[^>]*>Rezept</a>\s*</div>\s*<details class="slot-menu">~s',
    request('GET', '/')['body']));
check('meal swapped in this week cannot be deleted',
    redirects_to(request('POST', '/meals/delete', ['csrf' => $token, 'id' => $pastaId]), "/meals/edit?id=$pastaId")
    && str_contains(request('GET', "/meals/edit?id=$pastaId")['body'], 'ab heute eingeplant'));
check('swap POST without CSRF token is rejected', request('POST', '/swap/reset', ['date' => $todayKey, 'meal_time' => 'lunch'])['status'] === 400);
request('POST', '/swap/reset', $slotInput('lunch'));
request('POST', '/swap/reset', $slotInput('dinner'));

// Planning the next week (Woche 2): Saturday lunch Rösti, Monday lunch Pasta.
$nextSat = add_days($weekStart, 7);
$nextMon = add_days($weekStart, 9);
$satKey = $nextSat->format('Y-m-d');
$monKey = $nextMon->format('Y-m-d');
$blueprintInput = fn(int $day, string $text): array => ['csrf' => $token, 'blueprint' => 2, 'day' => $day, 'meal_time' => 'lunch',
    'type' => 'meal', 'text' => $text];
request('POST', '/week-blueprints/slot', $blueprintInput(1, 'Rösti'));
request('POST', '/week-blueprints/slot', $blueprintInput(3, 'Pasta'));
$planning = request('GET', '/planning');
check('Planen: the next week from Woche 2 with a ⋯ menu per slot, the other week blueprint, links', $planning['status'] === 200
    && str_contains($planning['body'], '<h1>Nächste Woche planen</h1>')
    && str_contains($planning['body'], 'Woche 2 · ' . format_week_dates($nextSat))
    && substr_count($planning['body'], '<details class="slot-menu">') === 14
    && str_contains($planning['body'], '<summary aria-label="Samstag Mittag ändern">')
    && str_contains($planning['body'], 'href="' . e(swap_url('/swap', $nextSat, 'lunch', false)) . '"')
    && str_contains($planning['body'], 'Stattdessen Woche 1 verwenden') && !str_contains($planning['body'], 'Verwirft')
    && str_contains($planning['body'], 'href="/planning/complete"') && str_contains($planning['body'], 'href="/week-blueprints"')
    && str_contains($planning['body'], 'href="/planning" aria-current="page"'));
check('Planen: health balance of the next week at the top',
    (bool)preg_match('~</hgroup>\s*<div class="balance"><header><h2>Ausgewogenheit</h2>~', $planning['body'])
    && !str_contains($planning['body'], 'title="Fleisch') && !str_contains($planning['body'], 'Magerer Fisch')
    && str_contains($planning['body'], '<span>Fettreicher Fisch</span><span><b>0</b> 1–2</span>')
    && str_contains($planning['body'], '<span>Hülsenfrüchte</span><span><b>0</b> mind. 2</span>')
    && str_contains($planning['body'], '12 Mahlzeiten ohne Gericht nicht bewertet'));
$planInput = fn(string $date, string $mealTime): array => ['csrf' => $token, 'date' => $date, 'meal_time' => $mealTime, 'planning' => 1];
$swapPage = request('GET', swap_url('/swap', $nextSat, 'lunch', false))['body'];
check('planning swap page: forms send planning, no warning about unused ingredients, back to Planen',
    substr_count($swapPage, 'name="planning" value="1"') === 3 && !str_contains($swapPage, 'bleiben übrig')
    && str_contains($swapPage, 'name="partner_date" value="' . $monKey . '"')
    && str_contains($swapPage, 'href="' . e(swap_url('/meals/new', $nextSat, 'lunch', false)) . '"')
    && str_contains($swapPage, 'href="/planning" role="button"'));
// Next Tuesday lunch: a meal whose ingredients keep until Monday and that needs advance preparation.
$nextTue = add_days($nextSat, 3);
request('POST', '/meals/new', ['csrf' => $token] + meal_input('Fisch', ['protein_source' => 'fish', 'shelf_life' => 'short',
    'leftovers' => 'eat_fresh']) + ['advance_prep' => '1', 'oily_fish' => '1']);
request('POST', '/week-blueprints/slot', $blueprintInput(4, 'Fisch'));
$blueprints = request('GET', '/week-blueprints')['body'];
check('week blueprint editor: health balance per week blueprint, rules not met in the saved message',
    substr_count($blueprints, '<h3>Ausgewogenheit</h3>') === 2
    && (bool)preg_match('~<h2>Woche 2</h2>\s*<div class="balance">.*?<span class="visually-hidden">Fettreicher Fisch</span>1</li>.*?'
        . '11 Mahlzeiten ohne Gericht nicht bewertet~s', $blueprints)
    && (bool)preg_match('~id="slot-2-4-lunch"(?:(?!</form>).)*<p class="flash success" role="status">'
        . 'Gespeichert\. · Geflügel 0 / 1–2 ⚠ · Hülsenfrüchte 0 / mind\. 2 ⚠</p>~s', $blueprints));
$freshWarning = 'Die Zutaten für Fisch halten evtl. nicht bis Dienstag.';
check('planning: freshness hint and protein source on Planen and in the week blueprint editor, not in the day and week view',
    str_contains($planning = request('GET', '/planning')['body'], '<li class="hint-not_fresh_short">Zutaten evtl. verdorben</li>')
    && str_contains($planning, '<span role="listitem" class="tag-protein_source-fish"><span class="visually-hidden">Proteinquelle: </span>Fisch</span>')
    && (bool)preg_match('~id="slot-2-4-lunch"(?:(?!</form>).)*tag-protein_source-fish(?:(?!</form>).)*'
        . '<li class="hint-not_fresh_short">Zutaten evtl. verdorben</li>~s', request('GET', '/week-blueprints')['body'])
    && !str_contains(request('GET', "/week?date=$satKey")['body'], 'not_fresh')
    && !str_contains(request('GET', '/?date=' . $nextTue->format('Y-m-d'))['body'], 'not_fresh'));
$listSection = fn(string $url): string => strstr(request('GET', $url)['body'], '<section id="liste">');
check('planning: freshness warning at the meals of the list, not on the day of delivery and not when swapping',
    str_contains($listSection(swap_url('/swap', $nextTue, 'lunch', false)), '<span class="warning">' . $freshWarning . '</span>')
    && !str_contains($listSection(swap_url('/swap', $nextSat, 'lunch', false)), 'halten evtl. nicht')
    && !str_contains($listSection($swapUrl('/swap', 'lunch')), 'halten evtl. nicht'));
check('planning: health balance warning at the meals of the list whose protein source changes a count',
    (bool)preg_match('~<strong>Pasta</strong>(?:(?!</button>).)*<span class="warning">Dann 2× Magerer Fisch \(max\. 1\)\.</span>\s*</button>~s',
        $satList = $listSection(swap_url('/swap', $nextSat, 'lunch', false)))
    && (bool)preg_match('~<strong>Rösti</strong>(?:(?!</button>).)*</span>\s*</button>~s', $satList)
    && !preg_match('~<strong>Rösti</strong>(?:(?!</button>).)*class="warning"~s', $satList));
check('advance preparation: reminder below the day before',
    (bool)preg_match('~<ul class="hints advance-prep" aria-label="Für morgen">\s*'
        . '<li class="hint-advance_prep">Vorarbeit für morgen Mittag: Fisch</li>\s*</ul>\s*<nav class="pager">~', request('GET', "/?date=$monKey")['body'])
    && !str_contains(request('GET', "/?date=$satKey")['body'], 'advance-prep'));
check('planning: health balance warning when skipping',
    str_contains(request('GET', swap_url('/swap/skip', $nextTue, 'lunch', false))['body'], '<p class="warning">Dann 0× Fettreicher Fisch (1–2).</p>'));
request('POST', '/week-blueprints/slot', $blueprintInput(4, ''));
check('the next week cannot be swapped while it is not planned',
    redirects_to(request('GET', swap_url('/swap', $nextSat, 'lunch')), "/?date=$satKey")
    && str_contains(request('GET', "/?date=$satKey")['body'], 'Diese Mahlzeit kannst du hier nicht ändern.'));
check('exchange while planning returns to Planen', redirects_to(request('POST', '/swap/exchange', $planInput($satKey, 'lunch')
    + ['partner_date' => $monKey, 'partner_meal_time' => 'lunch']), '/planning'));
request('POST', '/swap/skip', $planInput($monKey, 'lunch') + ['note' => '']);
$planning = request('GET', '/planning')['body'];
check('planning changes are marked, with the message at the top and reset warnings', str_contains($planning, 'Ausgelassen.')
    && str_contains($planning, '<p class="meal-name">Pasta <small class="swapped">getauscht</small></p>')
    && str_contains($planning, '<em class="skipped">Ausgelassen</em>') && str_contains($planning, 'Setzt auch Montag Mittag zurück.')
    && str_contains($planning, 'Verwirft deine Änderungen dieser Woche.'));
$nextDay = request('GET', "/?date=$satKey")['body'];
check('day view of the next week shows the planning, marked, without swap actions',
    str_contains($nextDay, 'Pasta <small class="swapped">getauscht</small>') && str_contains($nextDay, 'planning-open')
    && !str_contains($nextDay, 'class="swap"'));
check('reset while planning restores the week blueprint of both slots',
    redirects_to(request('POST', '/swap/reset', $planInput($monKey, 'lunch')), '/planning')
    && !str_contains($planning = request('GET', '/planning')['body'], 'getauscht') && !str_contains($planning, 'Ausgelassen</em>'));
request('POST', '/swap/skip', $planInput($monKey, 'lunch') + ['note' => '']);
check('choosing the other week blueprint discards the changes',
    redirects_to(request('POST', '/planning/blueprint', ['csrf' => $token, 'blueprint' => 1]), '/planning')
    && str_contains($planning = request('GET', '/planning')['body'], 'Woche 1 wird verwendet.')
    && str_contains($planning, 'Woche 1 · ') && str_contains($planning, 'Stattdessen Woche 2 verwenden')
    && !str_contains($planning, 'Ausgelassen</em>'));
check('invalid week blueprint is rejected', request('POST', '/planning/blueprint', ['csrf' => $token, 'blueprint' => 3])['status'] === 400);
request('POST', '/planning/blueprint', ['csrf' => $token, 'blueprint' => 2]);
// Re-use (FR-39): Gulasch on next Sunday lunch and Wednesday dinner.
$sunKey = add_days($nextSat, 1)->format('Y-m-d');
$wedKey = add_days($nextSat, 4)->format('Y-m-d');
request('POST', '/meals/new', ['csrf' => $token] + meal_input('Gulasch', ['prep_time' => 'slow', 'leftovers' => 'reheats_well']));
$gulaschSlot = fn(int $day, string $mealTime): array => ['csrf' => $token, 'blueprint' => 2, 'day' => $day, 'meal_time' => $mealTime];
request('POST', '/week-blueprints/slot', $gulaschSlot(2, 'lunch') + ['type' => 'meal', 'text' => 'Gulasch']);
request('POST', '/week-blueprints/slot', $gulaschSlot(5, 'dinner') + ['type' => 'meal', 'text' => 'Gulasch']);
$blueprints = request('GET', '/week-blueprints')['body'];
check('week blueprint editor: re-use choice for the later slot of the same meal only',
    !preg_match('~id="slot-2-2-lunch"(?:(?!</form>).)*formaction~s', $blueprints)
    && (bool)preg_match('~id="slot-2-5-dinner".*?formaction="/week-blueprints/reuse" name="reuse"\s+value="1" '
        . 'class="reuse">Reste von Sonntag Mittag verwenden</button>~s', $blueprints));
check('week blueprint editor: leftovers chosen, back at the slot',
    redirects_to(request('POST', '/week-blueprints/reuse', $gulaschSlot(5, 'dinner') + ['reuse' => '1']),
        '/week-blueprints#slot-2-5-dinner')
    && str_contains($blueprints = request('GET', '/week-blueprints')['body'], 'class="reuse">Frisch kochen</button>')
    && str_contains($blueprints, '<li class="hint-leftovers">Reste von Sonntag Mittag</li><li class="hint-reuse_old">Prüfen, ob noch frisch</li>')
    && request('POST', '/week-blueprints/reuse', $gulaschSlot(5, 'dinner') + ['reuse' => '2'])['status'] === 400);
$planning = request('GET', '/planning')['body'];
check('Planen: leftovers hints, cook double, and in the ⋯ menu the choice to cook fresh',
    str_contains($planning, '<li class="hint-leftovers">Reste von Sonntag Mittag</li><li class="hint-reuse_old">Prüfen, ob noch frisch</li>')
    && str_contains($planning, '<li class="hint-cook_double">Doppelte Menge für Mittwoch Abend</li>')
    && (bool)preg_match('~<form method="post" action="/planning/reuse">(?:(?!</form>).)*name="date" value="' . $wedKey
        . '">(?:(?!</form>).)*name="planning" value="1">\s*<button type="submit" name="reuse" value="0" class="reuse">'
        . 'Frisch kochen</button>~s', $planning)
    && !str_contains($planning, 'Verwirft'));
check('Planen: cooking fresh is saved, not marked as a change, but discarded with the other week blueprint',
    redirects_to(request('POST', '/planning/reuse', $planInput($wedKey, 'dinner') + ['reuse' => '0']), '/planning')
    && !str_contains($planning = request('GET', '/planning')['body'], 'Reste von Sonntag Mittag</li>')
    && str_contains($planning, 'class="reuse">Reste von Sonntag Mittag verwenden</button>')
    && !str_contains($planning, 'getauscht') && str_contains($planning, 'Verwirft deine Änderungen dieser Woche.'));
check('re-use choice: only when planning, with a valid value',
    request('POST', '/planning/reuse', $slotInput('dinner') + ['reuse' => '1'])['status'] === 400
    && request('POST', '/planning/reuse', $planInput($wedKey, 'dinner') + ['reuse' => 'x'])['status'] === 400
    && !str_contains(request('GET', "/?date=$wedKey")['body'], 'class="reuse"'));
request('POST', '/week-blueprints/slot', $gulaschSlot(2, 'lunch') + ['type' => 'meal', 'text' => '']);
request('POST', '/week-blueprints/slot', $gulaschSlot(5, 'dinner') + ['type' => 'meal', 'text' => '']);
request('POST', '/planning/blueprint', ['csrf' => $token, 'blueprint' => 2]);
request('POST', '/swap/skip', $planInput($monKey, 'lunch') + ['note' => '']);
check('no grocery list for a week not planned', redirects_to(request('GET', grocery_list_url($nextSat)), '/planning')
    && str_contains(request('GET', '/planning')['body'], 'sobald die Woche geplant ist')
    && !str_contains(request('GET', "/week?date=$satKey")['body'], 'Einkaufsliste'));
$complete = request('GET', '/planning/complete')['body'];
check('Planung abschliessen asks for confirmation', str_contains($complete, 'nicht wieder öffnen')
    && str_contains($complete, 'action="/planning/complete"'));
check('complete planning', redirects_to(request('POST', '/planning/complete', ['csrf' => $token]), '/planning')
    && str_contains($planning = request('GET', '/planning')['body'], 'Planung abgeschlossen.')
    && str_contains($planning, 'Die nächste Woche ist geplant.') && !str_contains($planning, 'slot-menu') && !str_contains($planning, 'Ausgewogenheit')
    && str_contains($planning, 'href="' . e(grocery_list_url($nextSat)) . '" role="button">Einkaufsliste</a>')
    && redirects_to(request('GET', '/planning/complete'), '/planning'));
check('completing again is refused', redirects_to(request('POST', '/planning/complete', ['csrf' => $token]), '/planning')
    && str_contains(request('GET', '/planning')['body'], WEEK_PLANNED));
check('a planning form after completion is refused',
    redirects_to(request('POST', '/swap/skip', $planInput($satKey, 'lunch') + ['note' => '']), '/planning')
    && str_contains(request('GET', '/planning')['body'], WEEK_PLANNED));
request('POST', '/week-blueprints/slot', $blueprintInput(1, 'Pasta'));
$nextWeek = request('GET', "/week?date=$satKey")['body'];
check('planned week: no marks, no notice, not affected by the week blueprints',
    !str_contains($nextWeek, 'swapped') && !str_contains($nextWeek, 'Ausgelassen') && !str_contains($nextWeek, 'planning-open')
    && str_contains($nextWeek, '<p class="meal-name">Rösti</p>') && !str_contains($nextWeek, 'Pasta'));
$nextDay = request('GET', "/?date=$satKey")['body'];
check('the next week can be swapped in the day view once planned', substr_count($nextDay, '<details class="slot-menu">') === 2
    && str_contains($nextDay, 'href="' . e(swap_url('/swap', $nextSat, 'lunch')) . '"') && !str_contains($nextDay, 'planning-open'));
check('swap in the planned next week', redirects_to(request('POST', '/swap/meal', $slotInput('lunch', $satKey)
    + ['meal_id' => $pastaId]), "/?date=$satKey")
    && str_contains(request('GET', "/?date=$satKey")['body'], 'Pasta <small class="swapped">getauscht</small>'));
$groceries = request('GET', grocery_list_url($nextSat))['body'];
check('grocery list includes swaps, excludes skipped slots, names meals without ingredients',
    !str_contains($groceries, 'Kartoffeln') && str_contains($groceries, 'Ohne Zutaten: Pasta</p>'));
check('reset of the swap restores the planned week',
    redirects_to(request('POST', '/swap/reset', $slotInput('lunch', $satKey)), "/?date=$satKey")
    && str_contains(request('GET', "/?date=$satKey")['body'], '<p class="meal-name">Rösti</p>'));
$advancePrepTag = '<span role="listitem" class="tag-prep_time-quick"><span class="visually-hidden">Zubereitungszeit: </span>'
    . 'Schnell (≤ 20 Min.)</span><span role="listitem" class="tag-advance_prep">Vorarbeit nötig</span>';
$satView = fn(): string => request('GET', "/?date=$satKey")['body'];
check('advance preparation: saved from the meal form', !str_contains($satView(), 'Vorarbeit nötig')
    && redirects_to(request('POST', '/meals/edit', $roestiInput + ['advance_prep' => '1']), "/meals#meal-$roestiId")
    && str_contains(request('GET', "/meals/edit?id=$roestiId")['body'], 'name="advance_prep" value="1" checked>'));
check('advance preparation: hint in the day view, after the prep time in the meal list and the swap choices',
    str_contains($satView(), '<li class="hint-advance_prep">Vorarbeit nötig</li>') && substr_count($satView(), 'Vorarbeit nötig') === 1
    && str_contains(request('GET', '/meals')['body'], $advancePrepTag)
    && str_contains(request('GET', $swapUrl('/swap', 'lunch', $satKey))['body'], $advancePrepTag));
$oilyTag = '<span role="listitem" class="tag-protein_source-fish"><span class="visually-hidden">Proteinquelle: </span>Fisch</span>'
    . '<span role="listitem" class="tag-oily_fish">Fettreicher Fisch</span>';
check('oily fish: switch with the advice in the meal form, saved from it, shown after the protein source',
    str_contains($newForm = request('GET', '/meals/new')['body'], '<div class="oily-fish">')
    && str_contains($newForm, 'name="oily_fish" value="1" >')
    && str_contains($newForm, 'Schwertfisch, Hai, Marlin und Thunfisch (auch aus der Dose) meiden, für Kleinkinder auch geräucherten Fisch.')
    && request('POST', '/meals/new', ['csrf' => $token, 'oily_fish' => '1'] + meal_input('Forelle', ['protein_source' => 'fish']))['status'] === 303
    && str_contains(request('GET', '/meals')['body'], $oilyTag)
    && request('POST', '/meals/new', ['csrf' => $token, 'oily_fish' => '1'] + meal_input('Voressen'))['status'] === 303
    && substr_count(request('GET', '/meals')['body'], 'class="tag-oily_fish"') === 2);
check('advance preparation: no reminder on past days',
    str_contains(request('GET', '/')['body'], '<p class="meal-name">Rösti</p>')
    && !str_contains(request('GET', '/?date=' . add_days(today(), -1)->format('Y-m-d'))['body'], 'advance-prep'));
check('advance preparation: switched off unless the value is 1', redirects_to(request('POST', '/meals/edit',
    $roestiInput + ['advance_prep' => 'x']), "/meals#meal-$roestiId")
    && str_contains(request('GET', "/meals/edit?id=$roestiId")['body'], 'name="advance_prep" value="1" >'));

check('unknown page returns 404', request('GET', '/nope')['status'] === 404);
check('wrong method returns 405', request('GET', '/week-blueprints/slot')['status'] === 405);
foreach (['/manifest.webmanifest', '/sw.js', '/offline.html', '/assets/app.css', '/assets/app.js',
             '/assets/icons/icon.svg', '/assets/icons/icon-192.png', '/assets/icons/icon-512.png',
             '/assets/icons/icon-maskable-512.png', '/assets/icons/apple-touch-icon.png'] as $file) {
    check("static file $file", request('GET', $file)['status'] === 200);
}

check('no logout', request('POST', '/logout', ['csrf' => $token])['status'] === 404
    && !str_contains(request('GET', '/')['body'], 'Abmelden'));
$cookies = [];

for ($i = 0; $i < 5; $i++) {
    request('POST', '/login', ['csrf' => csrf('/login'), 'password' => 'wrong']);
}
request('POST', '/login', ['csrf' => csrf('/login'), 'password' => 'test-password']);
check('throttled after 5 failures, even with the correct password',
    str_contains(request('GET', '/login')['body'], 'Zu viele Fehlversuche') && redirects_to(request('GET', '/'), '/login'));
check('no PHP errors in server log', !preg_match('/(Warning|Notice|Deprecated|Fatal)/', file_get_contents("$tmp/server.log")));

proc_terminate($server);
exec('rm -rf ' . escapeshellarg($tmp));
echo PHP_EOL . ($failures === 0 ? 'All tests passed.' : "$failures test(s) failed.") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
