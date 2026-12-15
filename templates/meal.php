<?php
declare(strict_types=1);

$cancel = $target['cancel'] ?? ($id === null ? '/meals' : "/meals#meal-$id");
// Entered ingredients and one empty row (FR-27, docs/decisions.md D-47).
$ingredientRows = array_filter($meal['ingredients'], fn(array $ingredient): bool => $ingredient['name'] !== '');
$ingredientRows[] = ['name' => '', 'category' => ''];
?>
<hgroup>
    <h1><?= $id === null ? 'Neues Gericht' : 'Gericht bearbeiten' ?></h1>
    <?php if ($target !== null): ?>
        <p><?= e($target['text']) ?></p>
    <?php elseif ($id !== null): ?>
        <p><?= $uses === 0 ? 'Nicht in den Wochenvorlagen' : e($uses) . '× in den Wochenvorlagen' ?></p>
    <?php else: ?>
        <p>Wähle bei jeder Eigenschaft einen Wert.</p>
    <?php endif ?>
</hgroup>
<?= flash_html($error === null ? null : ['text' => $error, 'error' => true]) ?>
<form method="post" action="<?= $id === null ? '/meals/new' : '/meals/edit' ?>">
    <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
    <?php if ($id !== null): ?>
        <input type="hidden" name="id" value="<?= e($id) ?>">
    <?php endif ?>
    <?php foreach ($target['fields'] ?? [] as $field => $value): ?>
        <input type="hidden" name="<?= e($field) ?>" value="<?= e($value) ?>">
    <?php endforeach ?>
    <label>
        Name
        <input type="text" name="name" value="<?= e($meal['name']) ?>" maxlength="<?= MAX_TEXT_LENGTH ?>" required
            <?= $meal['name'] === '' ? 'autofocus' : '' ?>>
    </label>
    <label>
        Rezept <small class="muted">Link, optional</small>
        <input type="url" name="recipe_url" value="<?= e($meal['recipe_url'] ?? '') ?>" maxlength="<?= MAX_URL_LENGTH ?>"
            placeholder="https://…" inputmode="url">
    </label>
    <?php foreach (MEAL_TAGS as $tag => $definition): ?>
        <fieldset class="tag">
            <legend>
                <?= e($definition['label']) ?>
                <?php if (isset($definition['hint'])): ?><small class="muted"><?= e($definition['hint']) ?></small><?php endif ?>
            </legend>
            <?php foreach ($definition['values'] as $value => $label): ?>
                <label class="<?= e(tag_class($tag, $value)) ?>">
                    <input type="radio" name="<?= e($tag) ?>" value="<?= e($value) ?>" required
                        <?= ($meal[$tag] ?? null) === $value ? 'checked' : '' ?>>
                    <?= e($label) ?>
                </label>
            <?php endforeach ?>
            <?php if ($tag === 'protein_source'): ?>
                <div class="oily-fish">
                    <label>
                        <input type="checkbox" role="switch" name="oily_fish" value="1" <?= !empty($meal['oily_fish']) ? 'checked' : '' ?>>
                        <span><?= e(MEAL_FLAGS['oily_fish']) ?> <small class="muted">z. B. Lachs, Forelle, Hering, Makrele, Sardinen</small></span>
                    </label>
                    <small class="muted">Schwertfisch, Hai, Marlin und Thunfisch (auch aus der Dose) meiden, für Kleinkinder auch geräucherten Fisch.</small>
                </div>
            <?php elseif ($tag === 'prep_time'): ?>
                <label>
                    <input type="checkbox" role="switch" name="advance_prep" value="1" <?= !empty($meal['advance_prep']) ? 'checked' : '' ?>>
                    <span><?= e(MEAL_FLAGS['advance_prep']) ?> <small class="muted">z. B. Teig, Marinade</small></span>
                </label>
            <?php endif ?>
        </fieldset>
    <?php endforeach ?>
    <fieldset class="ingredients">
        <legend>Zutaten <small class="muted">ohne Menge; Kategorie nur bei neuen Zutaten nötig</small></legend>
        <div class="ingredient-rows">
            <?php foreach ($ingredientRows as $ingredient): ?>
                <?php require __DIR__ . '/ingredient_row.php' ?>
            <?php endforeach ?>
        </div>
        <template id="ingredient-row">
            <?php $ingredient = ['name' => '', 'category' => ''] ?>
            <?php require __DIR__ . '/ingredient_row.php' ?>
        </template>
        <button type="button" class="secondary outline add-ingredient" hidden>+ Zutat</button>
    </fieldset>
    <datalist id="ingredient-names">
        <?php foreach ($ingredientCategories as $ingredientName => $category): ?>
            <option value="<?= e($ingredientName) ?>" data-category="<?= e($category) ?>"></option>
        <?php endforeach ?>
    </datalist>
    <div class="actions">
        <button type="submit">Speichern</button>
        <a href="<?= e($cancel) ?>" role="button" class="secondary outline">Abbrechen</a>
    </div>
</form>
<?php if ($id !== null): ?>
    <hr>
    <?php if ($uses === 0): ?>
        <form method="post" action="/meals/delete">
            <input type="hidden" name="csrf" value="<?= e(csrf_token()) ?>">
            <input type="hidden" name="id" value="<?= e($id) ?>">
            <button type="submit" class="secondary outline">Gericht löschen</button>
        </form>
    <?php else: ?>
        <p><small class="muted">Löschen ist nur möglich, wenn das Gericht nicht in den Wochenvorlagen eingetragen ist.</small></p>
    <?php endif ?>
<?php endif ?>
