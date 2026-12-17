# Showing Scheduler Repair

## Causes

- Managed showing creation incorrectly checked the recurring public movie-hour blocks intended to prevent private rentals. A normal Friday showing therefore conflicted with its own reserved movie hours.
- The three WordPress taxonomy tables used MyISAM. Multi-show generation correctly refused nontransactional taxonomy writes, but the editor did not display the failure reliably.
- Generated child showings omitted the entered capacity after the parent capacity was saved under its seat lock.

## Changes

- Availability checks still include recurring blocks by default for rentals. Managed single and multi-day showings explicitly omit only recurring blocks; real bookings, manual blocks, and other showings remain checked under the shared room lock.
- Failed schedule generation retains validated rows and a persistent inline error in Showing Details. Successful saves clear the retained input/error.
- Child showings inherit the entered capacity.
- Backed up and converted `NnW_terms`, `NnW_term_taxonomy`, and `NnW_term_relationships` to InnoDB. No category content was removed.

## Live Deployment And Recovery

- Used one persistent SSH connection.
- Private backup directory: `/home1/anrvxfmy/deploy-backups/showing-scheduler-20261102`.
- Deployed only availability.php, reservations.php, class-roxy-st-events.php, and class-roxy-st-cpt.php.
- Recovered Cat In The Hat: 32406 (Nov 6, 7:30 PM), 32415 (Nov 7, 7:30 PM), 32416 (Nov 8, 2:30 PM). All published with ticket products, 107-minute duration, existing image/trailer, and 250-seat capacity.
- Earlier incomplete attempt 32403 retained as a draft, not deleted.

## Verification

- PHP syntax checks on all changed files.
- Shared-room suite: 17 checks, including recurring rental protection, public showing allowance, real bookings, manual blocks, and another showing.
- Schedule-child suite: all 16 scenarios passed, including publication authority, rollback, retained failed rows, metadata, image, and capacity inheritance.
- Showing/booking collision regression passed.
- Real WordPress integration: three disposable weekend drafts, exact times/profiles, runtime/image/capacity retained, repeat save did not duplicate. Test records removed; no test posts published or mail attempted.
- Recovered published ticket products verified separately.
