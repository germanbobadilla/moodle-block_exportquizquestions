# Export Quiz Questions

**Export Quiz Questions** is a Moodle block that exports a quiz's questions — or every
quiz's questions in a course at once — in any installed question format (Moodle XML,
GIFT, Aiken, XHTML, and others), preserving question bank structure so a re-import
recreates it automatically. It can also export chosen quizzes as one Moodle backup (`.mbz`) that
restores them with all their settings and only the questions they use, or as one IMS
Common Cartridge (`.imscc`) file for other learning platforms.

📖 **[Full documentation](https://germanbobadilla.github.io/moodle-block_exportquizquestions/)**
— installation, usage, and the changelog.

## Which file to choose

| | Moodle backup (`.mbz`) | Common Cartridge (`.imscc`) |
| --- | --- | --- |
| Use it for | Another Moodle course or site | Other learning platforms |
| Questions | Every type | Multiple choice, true/false, short answer, numerical and essay |
| Marks, maximum grade, question shuffling | Kept | Kept in Moodle\* |
| Choice numbering, "Select one:", choice shuffling | Kept | Kept in Moodle\* |
| Time limit | Kept | Kept |
| Number of attempts | Kept | Kept from 1 to 5, otherwise unlimited |
| Password, dates, review options, question behaviour | Kept | **Not kept** |

\* When the site that restores the file has this plugin, version 1.6.1 or later. Files exported
with earlier versions don't have these settings: export them again.

**Before using a quiz restored from an `.imscc` file as an exam**, open its settings. Moodle's
importer sets *How questions behave* to an adaptive mode, where students can check each answer
and try again, and leaves the quiz without a password or dates. To copy a quiz between Moodle
courses, use `.mbz`.

## Quick install

```sh
git clone https://github.com/germanbobadilla/moodle-block_exportquizquestions.git blocks/exportquizquestions
```

Then log in as an admin and visit *Site administration > Notifications*, or run
`php admin/cli/upgrade.php`.

Requires Moodle 4.5 LTS or later. Verified on Moodle 4.5 LTS, 5.2, and 5.3 LTS. The settings
kept in `.imscc` files since 1.6.1 were tested on 5.3.

## Support

Please use the [GitHub issue tracker](https://github.com/germanbobadilla/moodle-block_exportquizquestions/issues)
to report bugs or request features.

## License

This program is free software: you can redistribute it and/or modify it under the
terms of the GNU General Public License as published by the Free Software Foundation,
either version 3 of the License, or (at your option) any later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY
WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A
PARTICULAR PURPOSE. See the [GNU General Public License](https://www.gnu.org/licenses/gpl-3.0.html)
for more details.
