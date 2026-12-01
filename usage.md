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

## IMS Common Cartridge (.imscc)

Select **Export as IMS Common Cartridge (.imscc)** under the block's form. On the page
that opens, tick the quizzes to include and select **Download .imscc**. The file is an
IMS Common Cartridge 1.1 package that other learning platforms can import, including
Moodle itself (**Restore** a course from the file).

- Each quiz becomes its own assessment, with only the questions that quiz uses.
- Nothing in the question bank is created or changed. This export does not use the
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
