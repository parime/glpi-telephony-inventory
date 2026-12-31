# Accessibility statement of Telephony inventory

[Version française](ACCESSIBILITY.md)

This statement covers the Telephony inventory plugin for GLPI 11 and GLPI 12: the
**Assets > Telephony inventory** page and its six tabs, the settings page and its seven tabs, and the tabs of the
plugin on a phone and on a profile. It follows
issue [#97](https://github.com/parime/glpi-telephony-inventory/issues/97).

## Compliance status

The **target** is level **AA** of RGAA 4.1 (the French standard) and WCAG 2.2. Compliance is **not
established**: no audit of the 106 RGAA criteria has been carried out, so no rate is given.

What follows comes from **automatic measurements** and a review of screenshots. These measurements only detect
some of the possible defects: a screen without a measured defect is not necessarily compliant.

## What was checked

Measured on 31 December 2026, GLPI 12.0.2, super-administrator account, interface in English, fictitious data.
22 screens: tabs of the page with their filters, previews (accepted and refused CSV file, trunks and numbers,
device conversion), expired preview, settings tabs, **IPBX** tab of a phone.

| Measurement | Before | After |
|---|---|---|
| Screens without an axe-core defect, light theme (`auror`) | 20 of 22 | 22 of 22 |
| Screens without an axe-core defect, dark theme (`midnight`) | 20 of 22 | 22 of 22 |
| Screens scrolling in both directions at 320 px | 6 | 0 |
| Screens with a wide table out of reach of the keyboard | 2 | 0 |
| Plugin pages without a level 1 heading | 21 of 21 | 0 |
| Hints of the settings linked to their field | 0 of 57 | 57 of 57 |

- **Empty screens** (no import yet): the six tabs have no axe-core defect in light theme.
- **GLPI 11.0.13**, light theme: same 22 screens, no axe-core defect.
- **200% zoom**: simulated with a 720 px window, half of 1440 px. No screen overflows.
- **Keyboard**: the Tab key goes through each screen. No trap, and the focus is visible on each element of the
  plugin. The settings tabs respond to the arrow keys, the help box opens with Space.
- **Input errors**: the refused field carries `aria-invalid` and a message written below it, linked with
  `aria-describedby`. The tab that contains it opens and the field gets the focus. Tried with an out-of-range
  number, a secret to enter again, and refused ranges, MAC prefixes and file.
- **Tooltips**: the plugin has none, explanations are written in the page.
- **Charts**: the plugin has none.

## Known defects

### In the plugin

- **Reference firmware**: a date or an address refused by the server is reported in a GLPI notification, without
  naming the row.
- **Tabs of the Assets > Telephony inventory page**: they are links announced as tabs. They respond to Tab, not to
  the arrow keys.
- **Additions made by script** (`public/js/telephonyinventory-a11y.js`): without JavaScript, hints and errors are
  not linked to their field and scrolling tables are out of reach of the keyboard.

### In GLPI itself

These cannot be fixed in the plugin. The measurements exclude the header, the menu, the tab bar of the item forms
and the select2 dropdowns.

- Tab of the plugin on a profile: GLPI draws the rights grid. Its checkboxes have no linked label and one column
  header is empty.
- "+" button of the dropdowns: out of reach of the keyboard in GLPI 11.
- Actions menu and back button of the item forms: hard to see focus.

## What was not checked

- **Real screen reader** (NVDA, JAWS, VoiceOver): not tried. The links between fields, hints and errors are checked
  in the page, not by listening.
- **Test by a person concerned**, voice control, screen magnifier.
- **Accounts with limited rights**, and the message of a device that cannot be ticked.
- **GLPI palettes** other than `auror` and `midnight`, dark theme in GLPI 11, contrast of hovered or pressed buttons.
- **Browsers** other than Chromium, languages other than English.
- **Columns of the plugin** in the GLPI phone list, CSV exports, emails and ticket content.

## Method

- **axe-core 4.10.3**, in Chromium (Playwright 1.57.0 image), 1440 x 1000 pixel window. WCAG 2.0, 2.1 and 2.2 A and
  AA rules, and best practices.
- **In continuous integration**: `tests/Unit/AccessibilityTemplatesTest.php` refuses the return of the defects fixed
  in the templates, and `tests/Unit/ScreenContrastTest.php` checks the colours.

## Reporting a defect

Open an issue on [GitHub](https://github.com/parime/glpi-telephony-inventory/issues) with the `accessibility`
label. Give the page, the browser and, if you use one, the assistive technology (screen reader, magnifier, voice
control).
