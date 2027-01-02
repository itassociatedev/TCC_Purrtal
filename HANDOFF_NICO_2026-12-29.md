# Handoff for Nico: asset changes on `project-brave-miel` (29 December 2026)

This covers everything pushed after `6415cea`, the commit you already merged on 28 December.

**Please look at section 3 first.** You wanted "one person copied to every unit" redesigned. A first version is in, and it needs your opinion before it goes live.

## 1. After pulling

1. Back up your database.
2. Run `php artisan migrate`. It adds one column, `archived_assets.set_snapshot`. It changes no existing rows.
3. Run `npm run build`, or leave `npm run dev` running.
4. Run `php artisan queue:restart`, then start your queue workers again.

There are no new packages and no new `.env` values.

A trial merge into `project-brave-nico` at `23c9e68` had no conflicts. Your 28 December index migration and this one touch different tables.

## 2. What changed

**New**

- **Add a whole set at once.** The Add form asks "Does it come with other items?". The asset on the form is the main item. Up to 19 more items get their own tags and the same place, person, status, supplier and dates.
- **Own person per asset**, when the quantity is 2 or more. See section 3.
- **Restoring an archived PC brings its set back**, in any order. A part given to someone else in the meantime stays with that person.
- **A new asset marked Broken, For Repair or Defective needs a photo.** An Excel file cannot carry photos, so the import lists the broken assets that still need one.
- **One approval for a new asset with a photo.** Before, the request and its photo were approved separately. If OneDrive does not take the photo, it waits in Photo Submissions, and a single new asset appears in the list after that.
- **The same request sent twice is kept once**, also when it has a file.
- **The Asset List has a Status filter**, next to Condition.

**Fixed**

- Import: a tag such as `IT-2024-050` was read as a range and became 27 assets. Only our own branch codes can be a range now.
- Import: a word in Unit Value no longer replaces a saved price with 0.
- Import: the check before importing shows more of what will be saved differently, and statuses are corrected to the spelling in Asset Settings.
- Import: a chosen branch must exist.
- Reporting an issue no longer runs into the request limit used by the notification check.
- A held asset can no longer be set to Disposed from a ticket.
- Confirming or declining a return also finishes its ticket.
- Icon buttons have names for screen readers.

**Faster**, measured on slow mobile data (1.6 Mbit/s) with about 9,000 test assets

| Page or action | Before | After |
|---|---|---|
| Asset List, first visit | 5.0 s | 2.7 s |
| Asset List, next visits | 2.3 s | 0.6 s |
| Missing Details, next visits | 2.0 s | 0.5 s |
| Approving about 20 photos | 6.3 s | 3.1 s |
| Excel masterlist, 8,900 assets | 17.8 s | 5.4 s |

The browser keeps the asset rows for up to 7 days, per user, and removes them at sign-out. Each visit still asks the server what changed.

## 3. Please check: own person per asset

Where: Asset Entry, Register New Asset, or Add on the Asset List. Set Quantity to 2 or more and keep Accountability on Individual.

How it works now:

- By default one person still gets every asset, as before.
- Ticking "Give each asset its own person" shows one list per tag. An asset can stay unassigned.
- The approver sees the person of each asset in the request.
- Shared accountability is unchanged: it still belongs to the whole team.

Questions for you:

1. Does a tick box fit what you had in mind, or did you want another layout?
2. Is one list per asset fine for large quantities? The limit is 50.

The screen is in `resources/js/Pages/Admin/AssetsAddAccountabilityFields.jsx`. The server part is `$ownPeople` in `AssetController::store()`, which reads `units[i].user_id`.

## 4. Choices we made

Tell us if you disagree with any of these.

- Different assets can have the same serial number. The site never refuses or matches an asset by it.
- A Disposed asset can still be transferred. Jamiero decided this.
- When the EVP confirms a return and nobody from IT is on it, the ticket stays open for IT.
- The items of a new set are saved at once, even when a photo still needs a review.
- Items in a set show ₱0 in Excel.

## 5. Where the code is

| Part | File |
|---|---|
| New set form | `resources/js/Components/Assets/NewSetItems.jsx` |
| Saving a new set | `AssetController::saveNewSet()` |
| Set back after a restore | `app/Services/ArchivedAssetSets.php` |
| Photo of a broken new asset | `BrokenAssetPhotos::checkNew()` |
| Import checks | `app/Support/ImportRowCheck.php`, `AssetImportController.php` |
| Return and its ticket | `AssetTickets::finishReturn()` |
| Rows kept in the browser | `resources/js/Utils/assetRows.mjs`, `useAssetRows.jsx` |

Tests for the new features: `tests/Feature/AssetApprovedFeaturesTest.php`.

## 6. Tests

On this branch: 625 PHP tests pass and 8 fail. Those 8 failed before these changes too: login, password reset (4), registration page, profile delete and system log delete. All 297 JavaScript tests pass.

On the trial merge with your branch, the 486 asset and ticket tests pass and the build works. The rest of the suite was not run on that merge.

## 7. Waiting for your answer

Five more fixes are ready but are **not** in this push. They wait for your answer, and Jamiero has the details. Please ask Jamiero directly, not here or in a GitHub comment.
