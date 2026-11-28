<?php
/* GenieACS connection settings.
 *
 * The ACS runs on the same host as this application since 2026-10-30
 * (previously 127.0.0.1). Port 7557 is nginx with basic auth in front of
 * genieacs-nbi, which listens on 127.0.0.1:17557. */
define("GENIEACS_URL", "http://127.0.0.1:7557");
define("GENIEACS_USER", "ispapi");
define("GENIEACS_PASS", "CHANGE_ME");
