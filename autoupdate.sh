#!/bin/sh
# sync the appointments every 30 minutes, run update.php (users, groups,
# rooms, weeks) separately when needed
cd "$(dirname "$0")" || exit 1
while true; do
	./sync.php
	sleep $((30*60))
done
