---
layout: page
title: Usage
---

## Exporting

On the block, choose **a specific quiz** or **all quizzes in this course**, pick a
format, then select **Export**.

- **A specific quiz** exports just that quiz's subcategory.
- **All quizzes in this course** rebuilds every quiz's subcategory and exports them
  all together in one file. A quiz with nothing to export is skipped rather than
  aborting the whole run.

## Exporting chosen quizzes (.mbz or .imscc)

Select **Export chosen quizzes (.mbz or .imscc)** under the block's form. On the page
that opens, tick the quizzes to include, then choose the kind of file:

- **Download Moodle backup (.mbz)**: to copy the quizzes to another Moodle course or
  site, with all their settings.
- **Download .imscc**: to move the quizzes to another learning platform.

## Moodle backup (.mbz)

The file is a regular Moodle backup holding only the chosen quizzes. Restore it from the
**Restore** page of the course you want the quizzes in (or as a new course).

- Every quiz setting comes back: timing, attempts, grading, review options, layout,
  password and the rest.
- Only the questions the quizzes use are included. For a random question, the whole
  category it draws from is included, so the restored quiz keeps drawing at random.
  Moodle's own course backup would include the whole question bank instead.
- The restored course gets its own copy of those questions. Each quiz's questions are in
  that quiz's own question bank, wherever they came from (a shared question bank, the
  course bank or the quiz's own); no question bank activity is added to the course. A
  category two quizzes use is copied into each. This is the same on Moodle 4.5 and 5.x, so a
  file exported on 4.5 can be restored on 5.x.
- Quizzes inside subsections come too.
- No user data: no attempts, grades, groups, logs or blocks.
- The option needs the **moodle/backup:backupcourse** capability (teachers have it by
  default). The site's backup defaults must not force user data into every backup.
- Questions from a question bank in another course are included too, and are copied into
  each quiz's own bank like the rest.

## IMS Common Cartridge (.imscc)

Select **Download .imscc** on the same page. The file is an IMS Common Cartridge 1.1
package that other learning platforms can import, including Moodle itself (**Restore** a
course from the file).

- Common Cartridge has no place for most quiz settings. The time limit and the number of
  attempts always go in the file. Use the Moodle backup to keep every setting.
- The marks, the maximum grade, question shuffling and, for multiple choice questions, the
  numbering of the choices, "Select one:" and choice shuffling are kept too when the file is
  restored on a Moodle site that has this plugin (1.6.1 or later).
- On a Moodle site with this plugin (1.6.4 or later), each quiz's questions end up in that
  quiz's own question bank. Without the plugin, Moodle puts them all in the course's shared
  question bank.
- **Check the quiz's settings before using it as an exam.** The password, dates, review
  options and question behaviour are not kept. Moodle's importer sets *How questions behave*
  to an adaptive mode, where students can check each answer and try again: change it to
  *Deferred feedback* if they should not.
- Each quiz becomes its own assessment, with only the questions that quiz uses.
- Exporting creates or changes nothing in the question bank. It does not use the
  "[shortname] | Quizzes" subcategories.
- Images in question text and feedback are included in the file.
- The **Random question slots** option works the same as for the other formats.

Common Cartridge defines only a few question types, so questions are converted like this:

| Moodle question type | In the cartridge |
| --- | --- |
| Multiple choice, one answer | Multiple choice |
| Multiple choice, several answers | Multiple response |
| True/False | True/false |
| Short answer, Numerical | Fill in the blank: fully correct answers only, matched exactly |
| Essay | Essay |

Questions of any other type (matching, drag and drop, select missing words, cloze,
calculated, description, ...) are left out, and so is a quiz that has none of the types above.
Common Cartridge scores choices all or nothing, so partial credit is not kept, and
short answer wildcards (`*`) and numerical tolerances are dropped.

## Question bank structure

Every course gets one `[shortname] | Quizzes` category in the question bank (it holds
no questions of its own) with one subcategory per quiz, named after the quiz, directly
underneath. When you export:

1. The relevant subcategory (or subcategories, for a bulk export) is rebuilt: emptied,
   then refilled with the questions that quiz actually uses, taken from whichever
   subcategories, banks, or contexts the quiz draws from.
2. The export is in the format you chose, with the category structure embedded in the
   file.

Importing a **bulk** export into another course — even one with no existing question
bank structure — recreates the same `[shortname] | Quizzes` category and per-quiz
subcategories automatically, with every question back in the right one.

Importing a **single quiz's** export (Moodle XML only) creates a new subcategory named
after the quiz, in whatever category you have selected on Moodle's import screen, and
puts the questions there — rather than this course's own `[shortname] | Quizzes`
grouping category, and rather than adding the questions directly into whatever category
you had selected. Other formats (GIFT, Aiken, etc.) don't support category markers at
all, so a single quiz's export in those formats is a flat list of questions.

## Random question slots

A random slot has no single fixed question, so you choose how it's handled:

- **Only as many questions as the quiz uses** (default) — one representative question
  per random slot. Slots that share an identical filter (e.g. "5 random questions from
  category X") still each get a distinct question.
- **All questions from their source categories** — every question the slot could ever
  draw from, including subcategories and tags if the filter uses them. This can be
  very large if the source category is a big, shared pool.
