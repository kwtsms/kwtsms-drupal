# Changelog

All notable changes to the kwtSMS module will be documented in this file.

## [Unreleased]

## [1.3.0] - 2026-12-30

### Added
- Drupal 12 support. The Commerce and SMS Framework parts need Drupal 10.3 or 11.

### Changed
- The checkout waits at most 5 seconds for kwtSMS when the service does not answer.
- A notice shows on the dashboard and the Gateway page when kwtSMS refuses the saved API username or API password.

### Fixed
- Bug fixes.

## [1.2.1] - 2026-12-27

### Upgrade
- Run database updates (`drush updb`) after the upgrade.
- With two-factor login on, HTTP Basic authentication no longer works for the two-factor roles. Give an API client an account without these roles.
- SMS login and SMS password reset need a phone number that belongs to one active account only.
- The new order SMS to the admins has its own template now. A text you edited is copied to it. Check the Order Paid (Admin) text before you switch on the payment received SMS.
- Order texts now show the order number, total and customer name, so an SMS can be longer.

### Added
- Commerce: payment received SMS to the customer and the admins. It is on for a new install. After an upgrade it is off: switch it on in the kwtSMS Integrations tab.

### Changed
- Arabic: test mode, Sender ID and queue use the same words as the kwtSMS account.

### Fixed
- Bug fixes.

## [1.1.2] - 2026-12-20

### Fixed
- Arabic: Sender ID wording matches the kwtSMS portal.
- Admin alerts now reach every admin number in the list.
- The Order placed, Order completed and Order canceled switches on the Integrations page now work: an order event that is switched off sends no SMS.
- Decimal credit values from the kwtSMS API are kept (balance, credits charged, SMS log); before, a balance of 0.5 read as 0 and stopped sending. Run database updates (drush updb) after the upgrade.
- The welcome SMS to a new user goes only to the one number in their phone field.
- A send with no usable answer from kwtSMS (timeout or broken reply) is not sent again during the queue-full (ERR013) wait, and the SMS log asks you to check the Sending Queue before you send it again.

### Changed
- Admin pages follow the Gin dark mode (colours are CSS variables; Claro stays light).
- README: order SMS need a `field_phone` field; how to add it.

## [1.1.1] - 2026-11-07

### Fixed
- Bug fixes.

### Added
- Integration name and version sent with requests.

## [1.1.0] - 2026-04-05

### Added
- Log retention policy.
- OTP request and SMS send events for other modules.
- Commerce: low stock alerts, shipping updates and abandoned cart reminders.
- SMS Framework bridge submodule.
- New templates and integration settings.
- GPL-2.0-or-later LICENSE.txt file.

### Fixed
- Bug fixes.

## [1.0.0] - 2026-03-27

### Added
- kwtSMS gateway integration with login and credential management.
- Bulk sending.
- OTP login and two-factor authentication.
- Password reset via SMS.
- User registration SMS notifications.
- Admin UI: Dashboard, Settings, Gateway, Templates, Integrations, Logs, Help.
- SMS templates with Drupal Token integration.
- SMS logging with filtering and CSV export.
- Dashboard with SMS stats.
- Daily sync.
- Arabic translations and RTL support.
- Drupal Commerce order notifications (kwtsms_commerce submodule).
