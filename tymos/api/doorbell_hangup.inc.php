<?php // POST — a doorbell call was hung up in TymOS (any device).
// Ends the 180 s warm-up of `doorbell_talk` (actions/alarm_notify.php): while anything holds that
// stream after an answered call, the Reolink keeps the call open (solid blue LED, house chimes
// silent on the next press). The warm-up runs as root, so we only drop a flag file it watches.
@touch('/tmp/tymos/talk_hangup');
echo '{"ok":true}';
