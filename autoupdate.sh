#!/bin/sh
while true; do
	./sync.php
	sleep $((30*60))
done
