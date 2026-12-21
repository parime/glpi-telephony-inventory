# glpi-plugin-template

[![License: GPLv3](https://img.shields.io/badge/license-GPLv3-blue)](LICENSE) [![PHP 8.2+](https://img.shields.io/badge/PHP-8.2%2B-777bb4)](setup.php) [![GLPI 11 | 12](https://img.shields.io/badge/GLPI-11%20%7C%2012-green)](setup.php) [![CI](https://img.shields.io/github/actions/workflow/status/parime/glpi-telephony-inventory/ci.yml?branch=main&label=CI)](https://github.com/parime/glpi-telephony-inventory/actions/workflows/ci.yml) [![Quality Gate](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=alert_status)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Coverage](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=coverage)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Security](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=security_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Reliability](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=reliability_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory) [![Maintainability](https://sonarcloud.io/api/project_badges/measure?project=parime_glpi-telephony-inventory&metric=sqale_rating)](https://sonarcloud.io/summary/new_code?id=parime_glpi-telephony-inventory)

GLPI (11 and 12) plugin template by parime. A new plugin starts compliant with the
[common plugin charter](CHARTE.md) (in French: licence, translations, security, structure, logic,
visual rules, menus, documentation, release) and with the common security checks
([parime/glpi-plugin-security](https://github.com/parime/glpi-plugin-security)).

## Getting started

1. **Use this template** on GitHub, then clone the new repository.
2. Replace `telephonyinventory` / `Telephonyinventory` / `TELEPHONYINVENTORY` / "Mon plugin" / "My plugin" with the plugin key
   and name everywhere (file names, code, Twig, `.po`, `.github/workflows/security.yml`), and adapt
   `NOTICE`, `CITATION.cff`, `tools/HEADER`, `AGENTS.md` and both READMEs.
3. Delete `CHARTE.md` from the new repository: the single reference is the template's one.
4. Protect the main branch and require the "security" and "CI" jobs.

## Reuse and citation

GPL-3.0-or-later: keep each file header and `NOTICE`, and cite the original project (see
`CITATION.cff`).

## Licence

GPL-3.0-or-later, see [LICENSE](LICENSE).
