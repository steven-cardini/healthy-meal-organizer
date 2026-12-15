# Requirements

Terms: see [glossary.md](glossary.md). Decisions: see [decisions.md](decisions.md).

## Vision

A web app (installable as PWA) for one household that shows what is cooked today and this week, and what to buy for it. Each week is planned from two alternating week blueprints.

## Users

One household. All members share one password and have the same rights (view and edit).

## Roadmap

| Phase   | Scope                                                                                     |
|---------|-------------------------------------------------------------------------------------------|
| 1 (MVP) | Week blueprints, day view, week view, week blueprint editor, meal list, login, PWA        |
| 2       | Meal tags (protein source, prep time, leftovers, …) and hints in the day and week view    |
| 3       | Swap on the spot: change or skip a meal on a date of the current week                     |
| 4       | Planning: plan the next week from its week blueprint before the groceries are ordered     |
| 5       | Ingredients, recipe link, grocery list                                                    |
| 6       | Health balance of a week based on scientific recommendations (Swiss food pyramid, WHO), using the protein source and kid suitability ([Health balance](#health-balance)) |
| Later   | Nice to have, low priority: (a) while swiping, the previous / next day or week is already shown next to the content (loaded in the background), so the switch needs no wait; (b) more week blueprints (e.g. Woche 3 and 4), minimum and maximum still open; (c) when skipping a meal whose ingredients keep only briefly, suggest moving it to a later slot whose meal keeps longer and skipping that one instead; (d) an optional note for an ingredient of a meal (e.g. *Haselnüsse* with note *ganz* or *gemahlen*), so the same ingredient can appear more than once for a meal if the notes differ (or one has none); open: how notes are shown in the ingredient suggestions; (e) a switch *Einfrierbar* for meals to cook double and freeze half, and a hint *Lange Zubereitung unter der Woche* for `slow` meals at dinner Monday to Friday ([nutrition.md](nutrition.md) N-4); (f) a switch *Babyportion vor dem Würzen möglich*, for meals from which an infant's portion can be taken before seasoning (N-3) |

"Later" is not specified yet. Earlier phases must not block it (see [architecture.md](architecture.md#extension-points)). Proposals for further nutrition rules: [nutrition.md](nutrition.md).

## Functional requirements (MVP)

### Week blueprints

- **FR-1** There are two week blueprints (together: *Wochenvorlagen*), *Woche 1* and *Woche 2*, each Saturday to Friday (NFR-7). Each day has two meal times, lunch and dinner (28 slots).
- **FR-2** A slot contains either a meal from the meal list, a note (e.g. "Eltern kochen"), or nothing.
- **FR-3** Weeks use the week blueprints alternately: the first week the app is used is *Woche 1*, each later week uses the other week blueprint than the week before, unless the other one was chosen when planning it (FR-22). A week blueprint is only the starting point for weeks not planned yet (FR-25).

### Views

- **FR-4** Day view (start page): weekday, date, week blueprint (*Woche 1* / *Woche 2*), lunch and dinner. Today, tomorrow and yesterday are labelled *Heute*, *Morgen*, *Gestern*. Shows today by default, with buttons for previous day, next day and (on other days) today. Swiping left / right shows the next / previous day. Past meal times are shown in grey: lunch from 14:00, dinner from the next day. Days of a coming week not planned yet are marked (FR-26).
- **FR-5** Week view: Saturday to Friday with lunch and dinner, the week blueprint and the dates as title (e.g. *Woche 1 · 14.–20.11.*), and today highlighted. Past meal times in grey (FR-4). A coming week not planned yet is marked (FR-26). Shows the current week by default, with buttons for previous week, next week and (in other weeks) this week. Swiping left / right shows the next / previous week.
- **FR-6** Empty slots are shown as *Nicht geplant*.

### Editing

- **FR-7** Week blueprint editor (*Wochenvorlagen bearbeiten*, linked from the *Planen* page, FR-22): shows all 28 slots of both week blueprints. Each slot can be set to a meal, a note, or empty (empty text field). Below a meal: its protein source (icon and text), the planning hints (FR-14), with the other week blueprint as the week before and after (weeks alternate, FR-3), and the re-use choice (FR-39).
- **FR-8** When entering a meal, existing meals are suggested. A name not in the meal list opens the new meal form (FR-9) with the name filled in; after saving, the meal is entered in the slot.
- **FR-9** Meal list: shows all meals with their number of uses in the week blueprints, and a button for a new meal. A meal opens a form to change its name, tags (FR-13), *Vorarbeit nötig* (FR-34), *Fettreicher Fisch* (FR-38), ingredients (FR-27) and recipe link (FR-29), or to delete it. A meal in use cannot be deleted (FR-21). Renaming a meal to the name of another meal shows an error.
- **FR-10** Meal names are unique (case-insensitive).

### Access

- **FR-11** All pages require login with the shared household password. A login stays valid on a device for 180 days after its last use. There is no logout.
- **FR-12** The app can be installed as a PWA on Android and iOS phones and tablets. It opens on the day view.

## Functional requirements (phase 2)

### Meal tags

- **FR-13** Every meal has exactly one value for each tag below; all tags are mandatory. In the meal form, no value is preselected.

| Tag (code) | UI label | Values (code: UI label) | Meaning |
|---|---|---|---|
| `protein_source` | Proteinquelle | `meat`: Fleisch, `poultry`: Geflügel, `fish`: Fisch, `legumes`: Hülsenfrüchte, `egg`: Ei, `dairy_cheese`: Milchprodukte/Käse, `tofu_meat_substitute`: Tofu & Fleischersatz, `none`: Keine Proteinquelle | Main protein source. `meat` is all meat except poultry (beef, veal, pork, lamb, game, sausages). `fish` includes seafood. `tofu_meat_substitute` includes seitan, tempeh, Quorn and plant-based mince. `none` is discouraged (warning icon) |
| `heaviness` | Bekömmlichkeit | `light`: Leicht, `medium`: Mittel, `heavy`: Schwer | Digestion time: 1.5–2.5 h, 3–4 h, 4–6 h or more |
| `prep_time` | Zubereitungszeit | `quick`: Schnell (≤ 20 Min.), `medium`: Mittel (20–40 Min.), `slow`: Lang (> 40 Min.) | Time and effort to prepare |
| `child_factor` | Kindertauglichkeit | `high_flyer`: Alle mögen es, `deconstructed`: Baukasten (einzeln servierbar), `acquired_taste`: Gewöhnungsbedürftig | How the children accept it. Baukasten: components can be served separately. Gewöhnungsbedürftig: the children like it less and only get a small portion to get used to it, plus a familiar part of the same meal (e.g. bread, rice, potatoes, plain vegetables), not a second dish |
| `shelf_life` | Haltbarkeit | `short`: Kurz (1–2 Tage), `medium`: Mittel (3–5 Tage), `long`: Lang (> 5 Tage) | How long the **uncooked** ingredients keep after delivery; the most perishable main ingredient decides |
| `leftovers` | Reste | `reheats_well`: Gut aufwärmbar, `eat_fresh`: Frisch essen | Whether the **cooked** meal still tastes good when reheated the next day |
| `vegetable_level` | Gemüse | `main_component`: Genug enthalten, `side_dish`: Gemüsebeilage kochen, `raw_veggies_needed`: Rohkost dazu | Whether the meal contains enough vegetables, and if not, what to add |

- **FR-14** Hints below a meal, each with an icon and text. Each view shows only those that help there (D-25); past meal times (FR-4) show none:
  - Day view (cooking): *Doppelte Menge*, *Reste*, *Vorbereitetes*, *Prüfen, ob noch frisch*, *Vorarbeit nötig*, *Gemüsebeilage kochen*, *Rohkost dazu*, *Vertraute Beilage dazu*. Not *Lange Zubereitung*: the prep time tag says it (FR-15).
  - Week view (looking ahead): *Doppelte Menge*, *Reste*, *Vorbereitetes*, *Prüfen, ob noch frisch*, *Vorarbeit nötig*, *Lange Zubereitung*.
  - *Planen* (FR-22) and week blueprint editor (FR-7), deciding: those of the week view, *2× gewöhnungsbedürftig an diesem Tag*, *Schweres Abendessen* and *Zutaten evtl. verdorben*.

  The hints:
  - *Doppelte Menge für den Abend* / *für morgen Mittag* / e.g. *für Mittwoch Abend*: a later slot re-uses the meal cooked here (FR-39); the first one is named. Slots are compared by date, including swaps (FR-16).
  - *Reste vom Mittagessen* / *vom Vorabend* / e.g. *von Montag Mittag*: the slot re-uses a `reheats_well` meal (leftovers, FR-39); named is the slot where the meal is cooked. As the meal is already cooked, only *Rohkost dazu*, *Vertraute Beilage dazu*, *2× gewöhnungsbedürftig an diesem Tag* and *Schweres Abendessen* are also shown.
  - e.g. *Vorbereitetes von Montag Mittag*: the slot re-uses an `eat_fresh` meal, i.e. a part prepared for it (e.g. a dough, FR-39). The meal is cooked fresh but faster: *Vorarbeit nötig* and *Lange Zubereitung* are not shown.
  - *Prüfen, ob noch frisch*: a re-use cooked or prepared more than 48 hours before (e.g. Monday lunch → Wednesday dinner).
  - *Vorarbeit nötig*: the meal needs advance preparation (FR-34).
  - *Lange Zubereitung*: `prep_time` is `slow`.
  - *Gemüsebeilage kochen* / *Rohkost dazu*: `vegetable_level` is `side_dish` / `raw_veggies_needed`.
  - *Vertraute Beilage dazu*: `child_factor` is `acquired_taste` (FR-13).
  - *2× gewöhnungsbedürftig an diesem Tag*: lunch and dinner of the date are both `acquired_taste`, also the same meal as leftovers.
  - *Schweres Abendessen*: `heaviness` is `heavy` at dinner, as it can disturb the children's sleep.
  - *Zutaten evtl. verdorben*: the meal is planned after its ingredients keep (FR-20), wherever it comes from (week blueprint, planning).
- **FR-15** The day view also shows the protein source (as a large icon and as text), prep time (not for a re-use, FR-39) and kid suitability of a meal. The meal list and the choices of *Anderes Gericht* (FR-17) show the same three tags, and after the prep time *Vorarbeit nötig* if set (FR-34). Wherever the protein source is shown as text, *Fettreicher Fisch* follows it if set (FR-38).
- **FR-34** *Vorarbeit nötig*: a meal can be marked as needing work hours or a day before cooking it (e.g. a dough). In the meal form a switch in the *Zubereitungszeit* group, off by default (also for meals created before it existed). Below the day view of the day before: *Vorarbeit für morgen Mittag: …* (or *Abend*), unless that slot re-uses the meal (FR-39); not on past days.

## Functional requirements (phase 3)

### Swap

Use cases: "I would rather eat X today", "ingredient Y was discounted", "ingredient Z for today's meal is used up". The groceries for a week (Saturday to Friday) arrive on its Saturday (or Friday evening).

- **FR-16** A swap changes the slot of one date of a planned week (FR-25) only. The day view and the week view show what is cooked on a date: the swap if there is one, otherwise the planned week (for a week not planned yet: its planning, FR-23, otherwise its week blueprint). A swapped meal is marked *getauscht*, a moved one *verschoben*. A skipped slot shows its note, or *Ausgelassen*. A slot whose meal was moved away shows *Verschoben auf* and the target (e.g. *Dienstag Mittag*), or only *Verschoben* once the target holds something else. Swaps are kept after their date.
- **FR-17** In the day view, slots that are not past (FR-4) of the current week, and of the next week once it is planned (FR-24), offer in a *⋯* menu:
  - *Anderes Gericht* (*Gericht planen* if the slot has no meal, e.g. a note):
    - *Gericht tauschen* (slot with a meal): exchange with a meal of the same week that is not past. The two slots exchange their meals. Only slots with a meal are offered, not those with the same meal.
    - *Gericht verschieben* (slot without a meal): move a meal of the same week that is not past to this slot. Its note is removed, and the other slot is then empty.
    - Or a meal from the meal list (*Aus der Liste*), filtered by prep time, protein source and ingredient, or a new meal (as in FR-8). Only this slot changes.
  - *Auslassen*: only for a slot with a meal (FR-18).
  - *Zurücksetzen*: only for a swapped slot (FR-19).
- **FR-18** *Auslassen* empties the slot for this date, with an optional note (e.g. "Spontaner Besuch bei den Grosseltern").
- **FR-19** *Zurücksetzen* restores the planned week for this slot and for every slot linked to a restored slot by an exchange or a move, even if that slot was changed again later, except past slots. Below *Zurücksetzen*, a warning names the other slots it restores (e.g. *Setzt auch Donnerstag Abend zurück.*). A new swap on a slot replaces its previous swap.
- **FR-20** Freshness warnings, never blocking. The uncooked ingredients keep from the Saturday of the week until Monday (`short`), Thursday (`medium`) or all week (`long`), i.e. the upper end of the `shelf_life` range.
  - At each exchange and move option (also when planning, FR-23): a meal would move to a later date after its ingredients keep.
  - At *Aus der Liste* and *Auslassen* (not when planning, nothing is bought yet): the current meal is `short` or `medium`, so its ingredients would be left over.
  - At each meal of *Aus der Liste* when planning: the meal would be planned after its ingredients keep.
  - The hint *Zutaten evtl. verdorben* (FR-14), when planning only: once the week is planned, the groceries are ordered.
- **FR-21** A meal cannot be deleted while it is in a week blueprint, or from today on in a planned week, the planning of the next week or a swap. Deleting a meal empties it on past dates of planned weeks and removes past swaps to it, so the planned meal shows there again (D-51). The meal list counts uses in the week blueprints only.

## Functional requirements (phase 4)

### Planning

The groceries for a week are ordered on Wednesday or Thursday before it. Before that, the week must be planned.

- **FR-22** *Planen* (page title *Nächste Woche planen*): shows the next week, Saturday to Friday, starting from the week blueprint in turn (FR-3). The other week blueprint can be chosen instead; this discards the changes made to the week so far, and a warning says so if there are any. The page links to *Wochenvorlagen bearbeiten* (FR-7). Planning is possible at any time, for the next week only. Below a meal: its protein source (icon and text) and the planning hints (FR-14).
- **FR-23** Each slot offers in a *⋯* menu the actions of FR-17 to FR-19, for the slots of the next week: *Gericht tauschen*, *Gericht verschieben*, *Aus der Liste* or a new meal, *Auslassen*, *Zurücksetzen*, which restores the week blueprint, and the re-use choice (FR-39). Until the week is planned, changes are marked as in FR-16 (e.g. *getauscht*, *Ausgelassen*), also in the day and week view. Once it is planned, they are no longer marked (a slot emptied by a move, or skipped without a note, then shows *Nicht geplant*); only swaps are.
- **FR-24** *Planung abschliessen* makes the next week a planned week, after a confirmation that says it cannot be reopened. Afterwards, changes are only possible as swaps in the day view (FR-16 to FR-19), and the *Planen* page says that the next week is planned and the week after can be planned from Saturday on.
- **FR-25** A planned week keeps what was planned: later changes to the week blueprints do not affect it. A week not planned by its Saturday becomes a planned week with its planning so far. Only the first week the app is used keeps following the week blueprints, as they are usually entered during that week.
- **FR-26** The day and week view show *Planung offen* at the top for a coming week not planned yet, for the next week with a link to *Planen*. Its meals are not shown in grey (grey means past, FR-4).
- **FR-39** Re-use: a slot re-uses what was cooked or prepared for the same meal in an earlier slot. For a `reheats_well` meal, the whole meal is reheated (*Reste*); for an `eat_fresh` meal, a prepared part is used (*Vorbereitetes*, e.g. a pizza dough), see FR-14. A slot re-uses the meal if *Reste von Montag Mittag verwenden* (or *Vorbereitetes von …*, e.g.) was chosen and the same meal is in an earlier slot up to 7 days before; a `reheats_well` meal also without a choice if the same meal is in the slot before, unless *Frisch kochen* was chosen. It re-uses the nearest such slot; if that slot re-uses the meal itself, the slot where it is cooked is named, and 48 hours (FR-14) count from there. The week blueprint editor (FR-7) and the *⋯* menu when planning (FR-23) offer the choice that changes something; choosing another meal for the slot discards it. A planned week keeps the choices; a swap (FR-16) has none. A re-use counts as a slot in the health balance (FR-35) and the grocery list (FR-31).

## Functional requirements (phase 5)

### Ingredients and recipe link

- **FR-27** A meal has zero or more ingredients, each only a name (no quantity, e.g. *Hackfleisch*). In the meal form, each ingredient is a row with name and category; *+ Zutat* adds a row, an empty name removes it. Names already used are suggested, except those already entered for the meal. Ingredient names are compared case-insensitively; a name entered twice for a meal counts once.
- **FR-28** Each ingredient name has one category, which applies to all meals using it. It is chosen when the name is used for the first time; for a known name it is selected automatically, or can stay empty. Changing it changes it for all meals. Categories, in this order: *Früchte & Gemüse*, *Fleisch & Fisch*, *Milchprodukte, Eier & frische Fertiggerichte*, *Brot & Backwaren*, *Pasta, Würzmittel & Konserven*, *Snacks & Süssigkeiten*, *Tiefkühlprodukte*, *Getränke, Kaffee & Tee*, *Wein, Bier & Spirituosen*, *Sonstige*.
- **FR-29** A meal has an optional recipe link (an `http` or `https` URL). In the day view, the *⋯* menu of a meal offers *Zutaten*, which opens a popup with its ingredients grouped by category in the order of FR-28, and the recipe link (*Rezept*, opening in a new tab), also for slots that cannot be changed (FR-17); then it has no other actions. On today's day view, the next meal to cook (the first slot with a meal that is not past) shows *Zutaten* and *Rezept* below the meal instead of in its *⋯* menu.
- **FR-30** The meal list marks meals without ingredients (*Keine Zutaten*).

### Grocery list

The groceries for a week are ordered after planning it (FR-24), from the grocery list.

- **FR-31** *Einkaufsliste* of a planned week (FR-24, FR-25), linked from the week view of a planned week and from the *Planen* page once the next week is planned. It combines the ingredients of all meals cooked in that week (FR-16: including swaps, without skipped slots and notes), each ingredient once, grouped by category in the order of FR-28 and sorted alphabetically. Below each ingredient, the meals using it, with *2×* if a meal is cooked in two slots (*3×*, …).
- **FR-32** Ingredients can be ticked off. Ticks belong to their week and are kept while the app is open, also on reload; closing the app clears them.
- **FR-33** Below the list, *Ohne Zutaten:* names the meals of the week without ingredients.

## Functional requirements (phase 6)

### Health balance

Only lunch and dinner are known, so the app rates the main meals of a week by their protein source and kid suitability, against household rules based on the recommendations below (D-51, D-57). Review and proposals: [nutrition.md](nutrition.md).

- **FR-35** *Ausgewogenheit*, per week: *Fleisch* (`meat`) at most 1, *Geflügel* (`poultry`) 1–2, *Fettreicher Fisch* (FR-38) 1–2, *Magerer Fisch* (`fish` without *Fettreicher Fisch*) at most 1, *Hülsenfrüchte* (`legumes`) at least 2, *Schwere Käsegerichte* (`dairy_cheese` with `heaviness` `heavy`) at most 3, *Gewöhnungsbedürftig* (`child_factor` `acquired_taste`) at most 2. Every slot with a meal counts, also the same meal in consecutive slots (FR-14: it is eaten twice). Slots with a note or nothing do not count. `vegetable_level` is not rated.
- **FR-36** At the top of each week blueprint in the week blueprint editor (FR-7), and of the *Planen* page while the next week is not planned (FR-22): next to the heading ⚠ and the number of rules not met (*3 nicht erfüllt*), or ✓ *Alles erfüllt*. Below, each rule not met, highlighted, with the icon of its tag value, its name, the count, the target (e.g. *Fettreicher Fisch 0 1–2*) and ⓘ; tapping it shows a short reason for the rule. Then after ✓, in one line, each met rule with a minimum by icon and count, its name and target as tooltip; met rules with only a maximum are not shown. If slots have no meal, below: *2 Mahlzeiten ohne Gericht nicht bewertet* (*1 Mahlzeit …*). In the week blueprint editor, the message after saving a slot (shown next to it) also names the rules of its week blueprint that are not met (e.g. *Gespeichert. Fettreicher Fisch 0 / 1–2 ⚠*).
- **FR-37** Warnings, never blocking, for each rule whose count a change would alter and which is then not met (e.g. *Dann 2× Fleisch (max. 1)*): at each meal of *Aus der Liste* and at *Auslassen* (FR-17, FR-23), counted on the entries of the week (FR-16). Exchanges and moves stay within the week, so they change no count.
- **FR-38** *Fettreicher Fisch*: a fish meal (`fish`) can be marked as oily fish (e.g. salmon, trout, herring, mackerel, sardines). In the meal form a switch in the *Proteinquelle* group, shown only while *Fisch* is chosen, off by default (also for meals created before it existed), with the advice *Schwertfisch, Hai, Marlin und Thunfisch (auch aus der Dose) meiden, für Kleinkinder auch geräucherten Fisch.* Saved for fish only.

Recommendations (per person):

- Swiss (SGE/BLV 2024): meat at most 2–3 times a week, including poultry and processed meat, processed meat sparingly; legumes at least once a week; 3 portions of grain products a day, at least half wholegrain; 2–3 portions of dairy a day. Fish 1–2 times a week (SGE, see [nutrition.md](nutrition.md#sources)). The household rules are stricter: meat and poultry together at most 3, legumes at least 2. They allow fish up to 3 times (oily at most 2, lean at most 1), as oily fish is preferred.
- WHO: at least 400 g of fruit and vegetables a day; whole grains, legumes and nuts; poultry and fish rather than red meat, processed meat only in limited amounts; salt below 5 g a day; free sugars below 10 % of energy; fat below 30 % of energy (saturated below 10 %, trans below 1 %).
- Household rules without a figure in the recommendations ([nutrition.md](nutrition.md) N-1, N-2, N-6): *Geflügel* at least 1, for protein and iron for the children; *Schwere Käsegerichte* at most 3, for the salt and saturated fat of cheese-heavy meals; *Gewöhnungsbedürftig* at most 2, as children learn a taste by repetition, but too much frustrates them; *Fettreicher Fisch* 1–2, for omega-3 (DHA) for children and, through breast milk, infants, at most 2 for pollutants; *Magerer Fisch* at most 1, as it has little omega-3 (N-1).
- Not measurable without breakfast, snacks and quantities: fruit, dairy, nuts, the wholegrain share, salt, sugar and fat.

Sources: [Schweizer Ernährungsempfehlungen, Kurzversion (BLV)](https://www.blv.admin.ch/dam/blv/de/dokumente/lebensmittel-und-ernaehrung/ernaehrung/merkblatt-schweizer-ernaehrungsempfehlung-kurz.pdf.download.pdf/Schweizer%20Ern%C3%A4hrungsempfehlungen_Kurzversion_DE.pdf), [Südostschweiz: SGE on the 2024 recommendations](https://www.suedostschweiz.ch/leben-freizeit/lebensmittel-pyramide-abwechslungsreich-und-nachhaltig-neue-ernaehrungsempfehlungen-24595) (processed meat sparingly), [WHO: Healthy diet](https://www.who.int/news-room/fact-sheets/detail/healthy-diet), [WHO Europe: Nutrition for a healthy life](https://who.int/europe/news-room/fact-sheets/item/nutrition---maintaining-a-healthy-lifestyle).

## Non-functional requirements

- **NFR-1 Language:** UI in German (Swiss spelling without "ß", informal "du"). Code and docs in English. Terms are mapped in [glossary.md](glossary.md).
- **NFR-2 Mobile-first:** works on phones, tablets and desktop.
- **NFR-3 Security:** HTTPS only. Only the `public/` folder is reachable via the web. Login is throttled. CSRF, XSS and SQL injection protection (see `AGENTS.md`).
- **NFR-4 Online only:** pages need a connection. When offline, the app shows a short notice.
- **NFR-5 Hosting:** shared Apache/PHP 8.5 hosting, SQLite, no build step.
- **NFR-6 Concurrency:** if two people edit at the same time, the last save wins.
- **NFR-7 Time:** time zone Europe/Zurich. Weeks run Saturday to Friday, as the groceries arrive on Saturday.

## Out of scope (phases 1–5)

Recipes stored in the app (other than a link), ingredient quantities, health balance, a "freezable" tag (later: roadmap (e)), individual user accounts, multiple households, offline data, email, notifications.
