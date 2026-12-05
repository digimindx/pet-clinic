# Clinic app skeleton

PHP 8.2+, no framework, no composer. Web root is `public/` only.

Run locally (after install.php has created config/database.php):

    php -S localhost:8000 -t public public/index.php
    # open http://localhost:8000/

Tests:

    php tests/run.php                      # SQLite temp file
    CLINIC_TEST_DRIVER=mysql CLINIC_TEST_HOST=127.0.0.1 CLINIC_TEST_PORT=3306 CLINIC_TEST_USER=root CLINIC_TEST_PASS=... php tests/run.php

Create or reset a user:

    CLINIC_PASS='a long password' php bin/create-user.php --username=dr.sara --name="Dr Sara" --role=veterinarian --must-change
    CLINIC_PASS='a long password' php bin/create-user.php --username=dr.sara --reset

See the Arabic code map (PDF) for every class and function.
