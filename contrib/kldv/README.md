# kldv-sync

`kldv-sync.php` fills the kldv database (groups, subjects and people over
the school years) from the real groups of Zermelo, as ez-portal stores them
with `courses.php` (tables `courses`, `course_members`, `course_versions`).
How the groups are mapped is described at the start of `kldv-sync.php`;
in short:

* a lesgroep of Zermelo is a `grp` with its subject (`grp2subj`,
  `year2grp2subj`), students in `ppl2grp`, teachers in `ppl2grp2subj`
* a stamklas has no lessons: every course of the klas becomes a lesgroep
  `1H1/wi` with its own students; the students of the stamklas itself are
  those who take at least half of the courses of the klas
* every group gets its afdeling in `year2afd2grp` (departmentCode `1ah`)
* `ppl_enter`/`ppl_exit` follow the versions of the groups in ez-portal
* existing groups are used; running it again changes nothing if Zermelo
  did not change; `grp2grp`, `targets`, `files` and `ppl2altlogin` are not
  touched

## use

```
KLDV_SOURCE_PASSWORD=... KLDV_TARGET_PASSWORD=... php contrib/kldv/kldv-sync.php \
    --source 'mysql:host=localhost;dbname=ezportal;charset=utf8mb4' --source-user ezportal \
    --target 'mysql:host=localhost;dbname=kldv;charset=utf8mb4' --target-user kldv \
    --dry-run -v
```

Leave out `--dry-run` to write. `--sisy ID` limits it to one roosterproject,
`--prune` also empties the groups of the school year that are in kldv but
not in Zermelo.

## try it locally with SQLite

```
php contrib/kldv/dump2sqlite.php kldv-dump.sql /tmp/kldv.sqlite
php contrib/kldv/kldv-sync.php --source ... --target sqlite:/tmp/kldv.sqlite --dry-run -v
```

## tests

```
php contrib/kldv/test.php [kldv-dump.sql]
```

The tests build a small ez-portal database with two versions of the
groups and sync it into an empty kldv database (`kldv-schema.sql`, the
structure without data) and, if a dump is given, into a copy of it.
