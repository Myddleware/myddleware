# Changelog

## 4.4.1

### Upgrading from 4.4.0-1: update the files before running the upgrade command

The upgrade command of version 4.4.0-1 contains a bug: it updates the files, then stops at the step "Update database..." with this error:

```
Class "App\Manager\Application" not found
```

To avoid it, update the files yourself first, so that the upgrade command runs with the fixed code. From the Myddleware directory:

1. Back up your database and stop the scheduled jobs. Check that no task is running.
2. Update the files, the vendors and the cache. If your instance follows a specific branch, use `git pull origin <branch>`.

   ```
   git pull
   composer install --ignore-platform-reqs
   rm -rf var/cache/*
   ```

3. Run the upgrade. It updates the database and builds the assets.

   ```
   php bin/console myddleware:upgrade
   ```

4. Check that it ends with "Myddleware has been successfully updated", then restart the scheduled jobs.

The two versions displayed in the final message can be identical, because the files were already updated in step 2.

#### If you already ran the upgrade command and got the error

The files are updated but the database is not, and the failed upgrade task is still open. It can block the next tasks ("another task running").

1. Delete the cache: `rm -rf var/cache/*`
2. Close the failed task in the database:

   ```sql
   UPDATE job SET status = 'End', end = NOW() WHERE status = 'Start' AND param = 'upgrade';
   ```

3. Run `php bin/console myddleware:upgrade` again.

### Added

- Webhooks: Myddleware can receive events sent by an application. The command `myddleware:webhook-url` displays the webhook URL of each compatible connector.
- Zoom connector (source only).
- Eventbrite connector: billing, shipping, work and home addresses.
- Formula function `generateError`, to put a document in error with a custom message.
- Command `myddleware:convert-json-data`, to convert old serialized data into JSON.
- System settings: maximum document search time (20 seconds by default). A search that takes longer is stopped and a message asks the user to add filters.

### Changed

- Document data are now stored directly as JSON. Data saved by version 4.4.0-1 are still readable.
- Salesforce connector: `RecordTypeId` is available as a duplicate field on the module Account.
- Docker: the Apache module `rewrite` is enabled.
- Documents: the modification date, removed in version 4.4, is replaced by the creation date in the document list, the document page and the search filters.
- Rule detail page: the field mapping tab is now a table organised like the rule edit page, with the target field first, then the source fields, the formula and the comment.

### Fixed

- Upgrade command: the database update failed because of missing classes.
- Notification email: the numbers of documents sent, in error, open and cancelled were always 0.
- Document list and document page: errors caused by the modification date removed in version 4.4.
- Document page: the date in the history table is now labelled "Date of reference".
- Rule simulation: fields using the formula function `lookup` were always empty. The simulation now returns the related record ID, including for a rule being created and for a lookup to a rule in the opposite direction.
- Rule simulation: when a formula fails, the error message is displayed instead of an empty field.
- Document list: searches are faster on large databases, the documents are no longer counted beyond the maximum number of results. The indexes of the table `document` are also changed by the upgrade: this step can be long on a big table.
- Document list: the sort field sent by the browser was added to the SQL query without any check.
- System settings: the table settings could be saved by any logged-in user. This is now restricted to administrators.
