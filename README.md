- does not support multiple branches per project in frontend

- at this moment, only types 'lesson' and 'activity' are displayed

- in student view: no list of groups is displayed

- in group view, no list of students is displayed

- als ln is 'Afgemeld', dan wordt het rooster niet goed weergegeven (afgemelde lessen staan niet in beeld, ook niet in het basisrooster)

Brian eigen: https://imgflip.com/i/3krbxe https://i.imgflip.com/3krbxe.jpg
Brian niet: https://imgflip.com/i/3krczb https://i.imgflip.com/3krczb.jpg

Patrick: https://imgflip.com/i/3l2seh https://i.imgflip.com/3l2seh.jpgh


## Running from cron

All scripts need `EZ_PORTAL_INSTITUTION` (the portal name, `ovc` for
ovc.zportal.nl, which also selects `config_ovc.php`) and must run from the
directory of ez-portal. `sync.php` and `update.php` share a lock; with
`--nowait` a run stops right away if the other one is still busy, so runs
never pile up. `chronic` (from moreutils) only prints (and so cron only
mails) the output of runs that fail.

    EZ_PORTAL_INSTITUTION=ovc
    # metadata (users, groups, rooms, weeks, holidays): twice a day
    7 6,13 * * *         cd /var/www/ez-portal && chronic ./update.php --nowait
    # appointments: every 10 minutes on school days, every hour otherwise
    */10 7-17 * * 1-5    cd /var/www/ez-portal && chronic ./sync.php --nowait
    23 * * * *           cd /var/www/ez-portal && chronic ./sync.php --nowait

To catch up once with the weeks before the current week of the school
years that are not archived:

    EZ_PORTAL_INSTITUTION=ovc ./update.php && EZ_PORTAL_INSTITUTION=ovc ./sync.php --all-weeks
