# hollywool-shopware

Open part of the Hollywool Shopware storefront: plugin components and their tests.

This repository is published from a private repository; changes arrive as export commits.
Pull requests from outside collaborators are not accepted.

## Contents

- `HollywoolPerf/src/Storefront/StructuredData/GtinProperty.php` — publishes a product's GTIN in
  schema.org structured data only when the code is a checksum-valid GS1 GTIN.
- `HollywoolPerf/tests/GtinPropertyTest.php` — its contract test (plain PHP CLI).

## Run the tests

```
php HollywoolPerf/tests/GtinPropertyTest.php
```
