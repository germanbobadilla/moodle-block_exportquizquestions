# Changelog

All notable changes to this plugin are documented here.

## 1.6.4 - 2026-12-31

* Changed: when an `.imscc` file from this plugin is imported on a site that has the plugin,
  each quiz's questions are moved into that quiz's own question bank. Moodle's Common Cartridge
  import puts them all in the course's shared bank (on 5.x a "System shared question bank" it
  creates); that bank is removed if it is left empty. Only questions from the file are moved.
* Tested on Moodle 5.3 by exporting two quizzes that use a System shared question bank and
  importing the file through the Restore page: each quiz has its 50 questions in its own bank,
  no shared bank is left, and the grades match.

## 1.6.3 - 2026-12-31

* Changed: the Moodle backup (`.mbz`) made on Moodle 4.5 also puts each quiz's questions in
  that quiz's own question bank, as on 5.x. A file exported on 4.5 restores on 5.x without
  adding a question bank to the course (Moodle 5.x turns course-bank questions in an older
  backup into a new question bank).
* Tested by exporting four quizzes (230 of the course's 1,651 questions) on Moodle 4.5 and
  restoring the file on 4.5 and on 5.3: settings and every slot kept, each quiz's questions in
  its own bank, no question bank added. Quizzes inside subsections are tested on 4.5 too (where
  an administrator has to enable them).

## 1.6.2 - 2026-12-30

* Changed: on Moodle 5.0 and later, the Moodle backup (`.mbz`) puts each quiz's questions in
  that quiz's own question bank, wherever they come from. Questions from a shared question
  bank are copied into a category of the same name in the quiz's bank, and no question bank
  activity goes into the file, so restoring never adds one to the course. A category that two
  quizzes use is copied into each. Moodle 4.5 still uses the course bank.
* Fixed: quizzes inside a subsection (Moodle 5.0 and later) were left out of the `.mbz`.
* Fixed: a cloze question in the `.mbz` lost its parts, which are questions of their own.
* Tested by restoring into new courses on Moodle 5.3 (a template with 17 quizzes, quizzes
  sharing random categories, quizzes in subsections) and 4.5, and with tests for copies of
  True/False, numerical and cloze questions with images.

## 1.6.1 - 2026-12-29

* Fixed: multiple choice questions exported to `.imscc` came back into Moodle with their
  choices numbered "a., b., c.", "Select one:" shown and shuffling off, whatever the
  original had. The file now carries these three settings, and the plugin applies them when
  the file is restored.
* Fixed: Moodle's importer gives every quiz from an `.imscc` file a total of 4 marks, 1 mark
  per question, a maximum grade of 10 and no shuffling, so 4 correct answers were enough for
  full marks. The marks, the maximum grade and question shuffling are now carried and applied
  in the same way, and the total is what the questions add up to.
* The site that restores the file needs this version too; elsewhere the questions import as
  before. Files exported with earlier versions don't have the settings: export them again.
* The README and the usage page say what each kind of file keeps, and what to check before
  using a quiz from an `.imscc` file as an exam.

## 1.6.0 - 2026-12-22

* New: export chosen quizzes as one Moodle backup (`.mbz`). The export page now has a
  **Download Moodle backup (.mbz)** button next to **Download .imscc**. Restoring the file
  brings the quizzes back with all their settings, which Common Cartridge cannot carry,
  and with only the questions they use: random questions bring the whole category they
  draw from. Moodle's own backup would include the course's whole question bank on
  Moodle 4.5. No user data is included.
* The backup is made with core's backup code and then trimmed: unused questions, empty
  categories and their files are removed. On Moodle 5.0 and later, the question bank
  activities the quizzes use go into the backup and are restored before the quizzes, so
  random questions point at the restored bank.
* Tested by restoring into new courses on Moodle 4.5 LTS and 5.3: settings identical,
  30 of 1,651 and 42 of 379 questions copied, every slot pointing inside the new course.
* The export page is now called "Export quizzes", and the block's link
  "Export chosen quizzes (.mbz or .imscc)".

## 1.5.0 - 2026-12-01

* New: export chosen quizzes as one IMS Common Cartridge 1.1 file (`.imscc`). A link on
  the block opens a page with a checkbox for each quiz. Each quiz becomes its own QTI 1.2
  assessment holding only that quiz's questions, with images included. Multiple choice,
  true/false, short answer, numerical and essay questions are converted; other types are
  left out. Nothing in the question bank is created or changed.
* Checked against core's Common Cartridge 1.1 schemas (`backup/cc/schemas11`), and by
  restoring the files with core's own Common Cartridge import on Moodle 4.5 LTS and 5.3,
  in both directions: every imported question kept its type and correct answers.
* Changed: now requires Moodle 4.5 LTS or later, and declares support for 4.5 to 5.3,
  the versions it is tested on. Sites on older Moodle versions keep 1.4.0.
* Added PHPUnit tests for the Common Cartridge export and a GitHub Actions workflow
  running moodle-plugin-ci on Moodle 4.5, 5.0, 5.2 and 5.3.

## 1.4.0 - 2026-10-17

* Marked the plugin `MATURITY_STABLE`, up from `MATURITY_ALPHA`. The version used for
  the initial directory submission predates most of what's in this changelog; since
  then it's been tested across three Moodle versions and verified against real
  production data multiple times, with real bugs found and fixed through that testing.
  From this version on, any change needs to be resubmitted to the Moodle Plugins
  directory as a new version, not just pushed to GitHub.

## 1.3.2 - 2026-10-16

* Added a plugin icon (`pix/icon.svg`): a quiz document with a question-row pattern
  and an export arrow badge. Verified it resolves correctly through Moodle's own icon
  pipeline (`image_url()` / `theme/image.php`) on both Moodle 4.5 LTS and 5.3.

## 1.3.1 - 2026-10-15

* Fixed: a quiz name containing a `/` (e.g. "Exam #1 - ... Ankle & Tib/Fib") broke the
  1.3.0 single-quiz category marker into two nested categories on import ("Tib" with a
  "Fib" subcategory inside it), instead of one category with the full, correct name.
  Moodle's category-path format uses `/` to separate nesting levels, escaped as `//`
  for a literal slash within a name; the marker now escapes it the same way core's own
  `assemble_category_path()` does. Bulk exports were never affected, since they already
  go through that core function directly.
* Verified against real quiz names containing a slash on both Moodle 4.5 LTS and 5.3:
  exactly one category created on import, with the full original name restored.

## 1.3.0 - 2026-10-15

* A single quiz's Moodle XML export now carries a one-level category marker (just the
  quiz name). Importing it through Moodle's own import screen - into any existing
  category, in any course - creates a new subcategory named after the quiz and puts
  the questions there, instead of adding them straight into whatever category you had
  selected. Only XML carries this; other formats (GIFT, Aiken, etc.) are unaffected,
  since they don't support category markers at all.
* The marker is built and inserted directly, without going through core's own
  category-marker handling (the code path behind the bug fixed in 1.2.3), so this
  can't hit that bug even indirectly.
* Verified against real data on both Moodle 4.5 LTS and 5.3: exported a quiz, imported
  it into a different course under an arbitrary existing category, and confirmed the
  quiz-named subcategory was created there with all its questions, with the course's
  own internal `[shortname] | Quizzes` grouping category correctly left out of it.
  Also confirmed in production, importing a file exported from this plugin into a
  Gurnick test server.

## 1.2.3 - 2026-10-12

* Fixed: bulk exports could come back as the raw export dumped inline in the browser
  instead of a downloaded file, with PHP warnings visible on the page, on sites that
  display PHP warnings. Cause: `setContexts()` was called with a `question_edit_contexts`
  object instead of a plain array of contexts. Core's own category-path building does a
  bare `foreach` over whatever it's given, and `question_edit_contexts` has no
  `Iterator`/`IteratorAggregate` implementation and only a *protected* property, so the
  loop always iterated zero times - every category's context came back unresolved, core
  emitted a PHP warning per category (continuing rather than failing), and on a site that
  displays warnings, that output broke the response headers before the actual file could
  be sent. Every real core caller passes an array (e.g.
  `$contexts->having_one_edit_tab_cap('export')`); this plugin now does too.
* Also wrapped the export in output buffering, so any other unexpected output from core
  during export can never corrupt the download, regardless of cause.
* This was present in every export this plugin has ever produced with category markers
  on (bulk mode, and single-quiz mode before 1.2.2); it was invisible on sites that don't
  display PHP warnings, which is why it went unnoticed until testing against a site that
  does. Verified by reproducing the exact warning locally against the real course data
  that triggered it, confirming the fix eliminates it with warnings forced on to match,
  and a full export/reimport round trip on both Moodle versions.

## 1.2.2 - 2026-10-10

* Fixed: exporting a single quiz no longer embeds category markers in the file. Moodle's
  own import screen defaults "Get category from file" to checked, which was silently
  redirecting a re-imported single-quiz file away from whatever category someone picked
  on the import form, even though nothing about a single quiz's export needs its
  structure rebuilt elsewhere. Bulk exports still embed markers, since recreating the
  whole course's structure elsewhere is the actual point of that mode.

## 1.2.1 - 2026-10-10

* The quiz dropdown is now disabled (and visibly greyed out) whenever "All quizzes in
  this course" is selected, instead of staying active but ignored.
* Replaced the longer inline help text on the export form with the standard Moodle "?"
  help icon next to the "Download" and "Random question slots" labels.

## 1.2.0 - 2026-10-10

* Restructured where subcategories are created: every course now gets one
  `[shortname] | Quizzes` category (no questions of its own) with one subcategory per
  quiz directly underneath, instead of each quiz's subcategory sitting loose under the
  question bank's top category.
* Added a "download" choice to the export form: a specific quiz (as before), or every
  quiz in the course at once. A bulk export rebuilds every quiz's subcategory, skipping
  any quiz with nothing to export rather than aborting the whole run, then exports all
  of them together in one file.
* Exports (single or bulk) now embed category structure in the file. Importing the file
  into another course, even one with no existing question bank structure, recreates the
  `[shortname] | Quizzes` category and each quiz's subcategory, with every question back
  in the right one.
* Verified against a real 23-quiz course (Moodle 5.3): all 23 subcategories built
  correctly under the shared parent, and a full export/reimport round trip into a brand
  new course recreated the entire structure with matching question counts. Verified
  the same way on Moodle 4.5 LTS with a synthetic multi-quiz course.

## 1.1.0 - 2026-10-08

* Added a choice to the export form for how random question slots are handled: "Only as
  many questions as the quiz uses" (one representative question per random slot, the new
  default) or "All questions from their source categories" (the previous 1.0.2 behaviour,
  which can be very large if the source category is a big shared pool).
* Verified on Moodle 5.3 LTS (2026-10-10): no code changes were needed. Confirmed via a
  full uninstall and reinstall through Moodle's own plugin manager (not just continued
  operation after an in-place core upgrade), plus the block's rendering and a full HTTP
  export round trip, all against real course data.
* "Only as many" uses the same random question loader as before, but asks for one pick per
  slot instead of draining the whole pool; slots that share an identical filter each still
  get a distinct question.
* Verified both modes against the real quiz with 5 random slots on Moodle 5.2 (sample mode:
  5 questions; full mode: unchanged at 2,261) and against a synthetic 3-random-slot quiz
  sharing an 8-question pool on Moodle 4.5 LTS (sample mode: 3; full mode: 8).

## 1.0.2 - 2026-10-08

* Random question slots are no longer skipped. Every question in the slot's source
  category (including subcategories and tags, if the filter uses them) is now included
  in the copy, resolved using core's own random question loader rather than
  re-implementing the filter matching. Several slots sharing the same filter (e.g.
  "5 random questions from category X") only resolve that pool once.
* Verified against a real quiz with 5 random slots pulling from a shared category and
  subcategory on Moodle 5.2, and against a synthetic random slot (added the same way
  Moodle's own "Add random questions" feature does) on Moodle 4.5 LTS.

## 1.0.1 - 2026-10-08

* Fixed quizzes whose slots use a "hidden" question version (current for the quiz, but
  no longer addable to new quizzes from the bank) being reported as having no questions
  to export. The quiz engine treats a hidden version as usable as long as it isn't a
  draft; the plugin now matches that rule instead of requiring "ready".
* Fixed the copy step for such questions: core's own XML export skips "hidden"
  questions outright, so the plugin now resets the status on its internal copy before
  exporting it into the quiz's subcategory, where it becomes a normal, fully usable entry.

## 1.0.0 - 2026-10-08

* Initial release.
* Lists the course's quizzes in a dropdown with a format dropdown and an Export button.
* Copies each quiz's questions into a subcategory named after the quiz, in the course's
  question bank, then exports that subcategory in the chosen format.
* Questions can come from any subcategory, bank, or context the quiz uses.
* Random question slots are reported and not copied.
* Verified on both Moodle 4.5 LTS (question categories in the course context) and
  Moodle 5.2 (question categories in a question bank activity), using real multi-category
  quizzes on each.
