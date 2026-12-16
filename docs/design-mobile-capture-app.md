# Design: NaviSuite Capture, a phone app for running-hour readings

**Status:** design only. No code, migration or database has been changed.
**Date:** 2026-12-16
**Builds on:** [checkpoint-3](checkpoint-3-windows-vessel-server.md) (vessel
server, HTTPS, firewall), [checkpoint-4](checkpoint-4-desktop-client.md)
(discovery, pairing a client), [checkpoint-7](checkpoint-7-files-security-backup.md)
(attachments, file sync, offline sign-in).

---

## 0. Summary

Engineers take running-hour (RH) readings walking round the engine room. Today
they write the numbers down and type them into the Counters page on a PC later.
This is the step they skip.

NaviSuite Capture is a small phone app that does one job well:

1. scan the QR sticker on a meter, or pick the component from a list;
2. take a photo of the meter;
3. the phone reads the digits itself, offline;
4. the engineer confirms or corrects the number;
5. the reading goes to the **vessel server over the ship's own Wi-Fi**.

The ship needs **no internet**. The phone talks only to the vessel server on
board. The vessel server saves the reading with the same rules as the Counters
page and runs the PMS scheduler. It sends the reading and the photo ashore
with the normal sync when a link is available.

| Decision | Choice |
|---|---|
| Where the phone sends readings | The vessel server only. Never the cloud. |
| Reading the digits | On the phone (Google ML Kit text recognition, offline). Nothing is sent anywhere to be read. |
| Rules for a reading | The existing `PmsCounterReadingService`. One set of rules for the web page and the app. |
| Out of Wi-Fi range | The phone keeps the reading and sends it later. |
| Trust between phone and server | A one-time pairing by QR code that pins the ship's certificate authority. |
| Who took the reading | The crew member's own account. The same users and passwords as on board. |
| The photo | Kept with the reading as an attachment. Synced ashore as evidence. |
| Platforms | Android first (most crew phones), iPhone second. |

---

## 1. Goals and non-goals

**Goals**

- An RH round of 50 meters takes a few seconds per meter, without a PC.
- It works with no internet on board, and in places with no Wi-Fi signal.
- A reading entered from the phone is the same as one entered on the Counters
  page: same checks, same history, same effect on PMS.
- Each reading shows who took it and keeps a photo of the meter.
- It is safe on a ship network: only paired phones, only signed-in crew, only
  their own vessel's components.

**Not in the first version**

- Any other PMS work from the phone (job completion, parts, defects). Section 12
  lists these as later steps; the API and pairing are designed to carry them.
- Requisitions, certificates and stock from the phone.
- Using the app ashore, or directly against the cloud.
- AI reading ashore of photos the phone could not read. The photo is kept, so
  this can be added later without changing the app.

---

## 2. How it fits on the ship

```
  Phone                         Ship Wi-Fi (crew only,        Vessel server (master PC)            Cloud
  NaviSuite Capture             no internet needed)           Apache + Laravel + MySQL
  ---------------------         ----------------------        ------------------------------       -----------
  scan QR, photo,       --->    access point on the    --->   /api/capture/v1  (new)        --->   normal sync
  read digits on phone          vessel server's LAN           PmsCounterReadingService             when a link
  queue if out of range                                       PmsJobScheduler                      is up
                                                              attachments (photo)
```

### 2.1 What the ship needs

- **A Wi-Fi access point on the vessel server's network.** Today crew PCs
  reach the master PC by cable ([direct-ethernet-setup.md](direct-ethernet-setup.md)),
  and the master PC's own Wi-Fi is only for internet. The access point is a
  separate, crew-only network:
  - WPA2 or WPA3 with its own password;
  - plugged into the same switch or cable network as the crew PCs, so it is
    inside the server's `LocalSubnet`, or its subnet added with
    `configure-firewall.ps1 -RemoteAddress`;
  - no internet needed, and none should be routed through it;
  - coverage in the engine room and other places with meters. Where coverage
    is poor, the app's queue (section 6) carries the reading until the
    engineer walks back into range.
- **No change to the firewall rules otherwise.** The app uses HTTPS on port
  443, and UDP 47810 for discovery, the same as crew PCs.

### 2.2 Why an app, not the web page on the phone

The Counters page already works on a phone that can reach the server. The app
is still worth building because:

| Need | Web page on the phone | App |
|---|---|---|
| Read the meter digits offline | No good option in the browser | ML Kit on the phone |
| Scan a QR sticker | Possible, but slow to start | Instant |
| Keep a reading when out of Wi-Fi range | No: the save fails | Yes: queued and sent later |
| The ship's own certificate | A certificate warning on every phone, or a CA profile installed by hand | Trusted after pairing (section 4) |
| Speed for a 50-meter round | A page load per save | Scan, photo, confirm |

A quick test of photo capture on the Counters page (a camera button using
`<input type="file" accept="image/*" capture="environment">`) is still useful
before the app is built. It tells us whether engineers like taking readings by
photo. It is not a substitute for the app.

---

## 3. What the engineer sees

### 3.1 One reading

1. Opens the app. It shows the vessel name and "Connected" or "Offline: 2
   waiting to send".
2. Taps **Scan** and points the phone at the QR sticker on the meter. The app
   opens the camera for that component. Without a sticker, they pick the
   component from the list (searchable, grouped by location, like the Counters
   page).
3. Takes the photo. A frame on the screen shows where to put the meter's
   digits.
4. The phone reads the number and shows:

   > **Main Engine**
   > Reading: **6,530 h**  (edit)
   > Last: 6,490 h on 14 Dec · +40 h · 20 h/day
   > Date: today  (change)

   If the phone is not sure of the digits, the box is left empty with the
   photo above it, and the number keypad opens.
5. Taps **Save**. Within Wi-Fi range it is sent at once and shows "Saved" or
   the server's message (for example "The meter can't go backwards…"). Out of
   range it shows "Will send when connected".
6. The app returns to **Scan** for the next meter.

### 3.2 Checks on the phone

The app repeats the server's simple checks so the engineer sees a problem
before walking away from the meter:

- lower than the last reading the phone knows;
- more than 24 hours a day since the last reading;
- a reading already taken today for this component.

These are warnings only. The server makes the final decision (section 5.3),
because another crew member may have entered a reading the phone has not
heard about yet.

### 3.3 The round list

A second tab lists the vessel's counters with the date of the last reading,
and marks those not read for more than N days (default 7). This is the
engineer's to-do list for the round.

---

## 4. Pairing a phone with the ship

A phone must be paired once before it can talk to the server. Pairing does
two things: it tells the phone which server to trust, and it gives the phone
its own revocable credential.

### 4.1 Steps

1. An administrator on board opens **Settings > Phones > Pair a phone** on the
   vessel server. This needs a new permission, `capture.devices.manage`
   (section 8).
2. The page shows a QR code, valid for 10 minutes. It holds:

   | Field | Example | Use |
   |---|---|---|
   | `v` | `1` | Pairing format version |
   | `vessel` | `MT BANGLAR AGRADOOT` | Shown on the phone before it accepts |
   | `hosts` | `["192.168.50.10","navisuite-agd.local"]` | Addresses to try |
   | `ca_sha256` | `9F:2C:…` | Fingerprint of the vessel's CA certificate |
   | `code` | 32 random characters | One-time pairing code |

3. The phone scans it, downloads `/navisuite-ca.crt` (already served, see
   checkpoint 3 section 4.1) and checks its fingerprint against `ca_sha256`.
   If it does not match, pairing stops.
4. Over HTTPS, now trusting only that CA, the phone calls
   `POST /api/capture/v1/pair` with the code, a device name ("Samsung A54 —
   2nd Engineer") and its platform. The server answers with a **device id and
   device secret**.
5. The phone stores the CA, the addresses, the device id and the secret in the
   phone's secure storage (Android Keystore, iOS Keychain).
6. The administrator sees the phone listed, with its name, who paired it and
   when it was last seen.

### 4.2 Trust

- The app trusts **only the vessel's own CA** for this server, not the phone's
  public CAs and not any other ship's CA. The server certificate is renewed
  automatically (checkpoint 3 section 4.2). The CA stays the same for 10 years,
  so renewals need nothing on the phone.
- If the CA is ever replaced (a new vessel server, a disaster recovery without
  the old `secrets\`), every phone must be paired again. The app says so
  clearly instead of showing a certificate error.

### 4.3 Removing a phone

**Settings > Phones** lists every paired phone with **Remove**. A removed
phone's secret stops working at its next request; the app then asks to be
paired again. Its queued readings stay on the phone and are shown as "Not sent:
this phone was removed from the ship".

---

## 5. The capture API on the vessel server

### 5.1 Where it runs

- Only in vessel mode (`APP_MODE=vessel`). On the cloud the routes are not
  registered, so a phone can never write to the cloud directly. This follows
  ADR-001: the vessel is the author of its PMS readings.
- New route file `routes/capture.php`, prefix `/api/capture/v1`, JSON only,
  no sessions or cookies.

### 5.2 Authentication

Every request after pairing carries two credentials:

| Header | What | Proves |
|---|---|---|
| `X-Device-Id`, `X-Device-Signature` | The device id, and an HMAC-SHA256 of the method, path, timestamp and body hash, keyed with the device secret | This is a paired phone that was not removed |
| `Authorization: Bearer <user token>` | A short-lived token from `POST /session` | Which crew member is using it |

- **Device signature.** The secret itself is never sent after pairing. The
  server stores only a hash of the secret; `X-Timestamp` must be within 5
  minutes of the server clock, and a signature is accepted once (a nonce
  cache), so a captured request cannot be replayed.
- **User sign-in.** `POST /api/capture/v1/session` takes the email and password
  and checks them like the web sign-in does on board: the bcrypt hash in the
  local `users` table, refused for deactivated users, 5 wrong attempts a minute
  ([UserAccess](../app/Support/UserAccess.php)). It returns a user token valid
  for 12 hours (one watch plus margin) that only works with this device.
- **Switching user.** Several engineers may share one phone. **Sign out** on
  the phone ends that user's token; the device stays paired.
- **Permission.** The user must have `pms.edit`, the same permission as saving
  on the Counters page (`routes/web.php`, `pms.counters.store`), and their role
  must belong to this vessel (the existing `authorizePmsEdit`).

### 5.3 Endpoints

| Method and path | Purpose |
|---|---|
| `POST /pair` | Exchange a pairing code for a device id and secret (section 4) |
| `POST /session` | Sign a crew member in on this device |
| `DELETE /session` | Sign out |
| `GET /counters` | The vessel's counters: id, name, location, path, QR code, last value and date, average h/day, shared-meter parent. The app keeps a copy for offline use. |
| `POST /readings` | Save one reading with its photo (below) |
| `GET /readings/{client_id}` | The outcome of a reading the phone sent before (for retries) |

**`POST /readings`** is `multipart/form-data`:

| Field | Required | Notes |
|---|---|---|
| `client_id` | yes | UUID made on the phone when the reading was taken. Makes a retry safe (section 6.2). |
| `component_id` | yes | The `pms_components` id |
| `reading_date` | yes | `YYYY-MM-DD`, the day the meter was read, not the day it was sent |
| `value` | yes | Hours, one decimal |
| `taken_at` | yes | Phone time of the photo, for the record only |
| `read_by` | yes | `phone` (digits read on the phone and accepted), `phone_corrected` (read, then edited) or `typed` |
| `ocr_value`, `ocr_confidence` | no | What the phone read, before any correction |
| `photo` | no | JPEG, at most 1600 px on the long side, about 150–300 KB |

The server:

1. checks the device, user and permission;
2. if `client_id` was already processed, returns the stored outcome (no second
   reading);
3. refuses a shared-meter component with the same message as the page ("Record
   readings on MAIN ENGINE instead.");
4. calls `PmsCounterReadingService::record()` with the date, value and the
   user's id. All the existing rules apply: no future date, one reading a day,
   the meter can't go backwards, at most 24 h a day, and the PMS jobs on the
   component are recalculated;
5. stores the photo through `SafeUpload` as an attachment and links it to the
   reading (section 7);
6. returns the saved reading and the component's new last value, or the
   validation message.

| Outcome | HTTP | Body |
|---|---|---|
| Saved | 201 | `{ "status": "saved", "reading": {...}, "component": {...} }` |
| Already saved earlier (retry) | 200 | the same, from the stored outcome |
| Rule broken | 422 | `{ "status": "rejected", "field": "value", "message": "The meter can't go backwards: 14 Dec 2026 already reads 6,490.0 h." }` |
| Not allowed | 403 | message |
| Device removed or user signed out | 401 | `{ "status": "unpaired" }` or `{ "status": "signed_out" }` |

The rate limit is `throttle:capture`, 120 requests a minute per device. That
is well above a fast round and well below anything that could load the server.

---

## 6. Offline on the phone

### 6.1 The queue

Every reading is written to a local database on the phone (SQLite) **before**
it is sent. A reading moves through:

```
  taken --> sending --> saved
                    \-> rejected (the server's rule message; shown to the engineer)
                    \-> waiting  (no connection; retried)
```

- The app tries to send whenever it is open and the vessel server answers
  `GET /health`, and every 2 minutes in the background where the phone allows
  it (Android WorkManager, iOS background fetch).
- Readings are sent oldest first, **one at a time per component**, so a later
  reading never arrives before an earlier one and gets refused as "the meter
  can't go backwards".
- A rejected reading stays in a **Needs attention** list with its photo and
  the message. The engineer can correct the number or date and send it again,
  or delete it.
- Photos of saved readings are removed from the phone after 7 days.

### 6.2 Retries without duplicates

A reading can reach the server while the answer is lost (the engineer walks
out of range mid-request). The phone then does not know whether it was saved.

- Every reading has its `client_id`. The server records the outcome of each
  `client_id` it processes (table `capture_submissions`, section 7).
- On retry, the server sees the `client_id` and returns the first outcome. No
  second reading is created, and the "one reading a day" rule is never
  triggered by the phone's own retry.

### 6.3 The counters list offline

- `GET /counters` is fetched at sign-in and whenever the app is connected, at
  most every 10 minutes.
- Offline, the app uses its last copy for the component list, QR lookup and
  the warnings in section 3.2. It shows how old the copy is ("Last updated
  2 h ago").
- After each saved reading, the server's answer updates the copy for that
  component, so the next warning uses the new last value.

---

## 7. Data model changes

All on the existing database; nothing changes for the web page.

| Change | Why | Sync (config/sync.php) |
|---|---|---|
| `pms_counter_readings.source` (`web`, `phone`, `phone_corrected`, `typed_on_phone`), default `web` | Shows how a reading was taken; lets the office compare photo readings with typed ones | Goes up with the reading (existing rule, `direction: up`) |
| `pms_counter_readings.ocr_value` (decimal, null) | What the phone read before any correction | Up |
| New `attachment_counter_reading` (`attachment_id`, `counter_reading_id`) | Links the meter photo to its reading | New rule, `direction: up`, references `attachments` and `pms_counter_readings`, like `attachment_stock_consumption` |
| New `capture_devices` (id, vessel, name, platform, secret hash, paired by, paired at, last seen, removed at) | Pairing and removal | **Not synced.** A phone belongs to one ship's server. |
| New `capture_pairing_codes` (code hash, expires at, created by, used at) | One-time pairing codes | Not synced |
| New `capture_tokens` (token hash, device, user, expires at) | User sign-in on a device | Not synced |
| New `capture_submissions` (client id, device, reading id, status, message, created at) | Safe retries (section 6.2) | Not synced; purged after 90 days |

The photo itself uses the attachment pipeline from checkpoint 7 unchanged:
`SafeUpload` checks the content type and records the SHA-256, the
`attachments` row syncs with its `strict_scope` rule, and the file travels
over `/api/sync/v1/files` within the per-cycle budget. A slow link delays the
photo, never the reading.

---

## 8. Security

| Risk | Control |
|---|---|
| Someone on the ship's Wi-Fi who is not crew | Only paired phones are answered; a pairing code needs an administrator and expires in 10 minutes |
| A lost or stolen phone | Remove it in **Settings > Phones**; its secret stops working at once. User tokens expire within 12 hours anyway. |
| A crew member using someone else's phone | They sign in with their own account. Every reading records the user, the device and the source. |
| A fake server on the Wi-Fi | The phone trusts only the CA fingerprint from the pairing QR |
| A replayed or altered request | HMAC signature over method, path, timestamp and body hash; 5-minute window; nonce cache |
| Writing to another vessel's components | The vessel server holds only its own vessel; the component must belong to the user's vessel |
| A malicious upload | `SafeUpload`: type from content, allow-list (JPEG only for this endpoint), 5 MB limit, random file names, PHP never runs in upload folders |
| Guessing passwords through the app | The same 5-a-minute limit as the web sign-in, per user and per device |
| Secrets on the phone | Device secret and user token only in Android Keystore or iOS Keychain; the app's own database holds no passwords |
| Secrets on the server | Device secrets, pairing codes and user tokens stored only as hashes |

New permission: `capture.devices.manage` for pairing and removing phones. By
default it goes to the Master and Chief Engineer roles on board and to the
super admin.

---

## 9. The phone app

| Part | Choice | Notes |
|---|---|---|
| Framework | Flutter | One code base for Android and iPhone; good camera, ML Kit and SQLite plugins. React Native is a fair alternative if the team knows it better. |
| Reading digits | Google ML Kit Text Recognition v2 (on-device model) | Works with no internet. The app keeps only digit groups inside the on-screen frame and picks the one closest to the expected value (last value + average × days). |
| Seven-segment meters | Test early | Some mechanical and LCD meters read badly with general text recognition. If needed, add a small seven-segment model (TensorFlow Lite) for those. |
| QR codes | ML Kit barcode scanning, on-device | |
| Local storage | SQLite for the queue and counters copy; Keystore/Keychain for secrets | |
| Network | HTTPS only, pinned to the vessel CA; tries each address from pairing | Finds a changed address by the same discovery broadcast the desktop client uses (UDP 47810) |
| Languages | English first; Bangla labels in a later release | |
| Size and phones | Android 9 or newer, iOS 15 or newer | Typical crew phones |
| Distribution | Android: signed APK installed from the vessel server's download page, or Google Play private app (Managed Google Play). iPhone: TestFlight for the pilot, then Apple Business Manager custom app. | The vessel server can host the APK so phones can install it without internet. |
| Updates | The app checks the vessel server for a newer APK; the server gets it with its own updates | Ships may go months without internet |

---

## 10. QR stickers

- Each component with a running-hour counter gets a sticker with a QR code
  and the component's name in plain text.
- The QR holds `navisuite:c/<component sync_uuid>`: no address, no secret, so a
  photo of the sticker reveals nothing. It works only in a paired app.
- A new **Print QR labels** button on the Counters page prints the vessel's
  stickers on A4 label sheets (for example 3 × 8 per sheet), filtered by
  location.
- Shared-meter components (`counter_parent_id`) get no sticker; their parent's
  sticker is the one to scan.
- Stickers must survive the engine room: laminated or polyester labels.

---

## 11. Rollout

| Step | What | How we know it works |
|---|---|---|
| 0. Quick test | Camera button on the Counters page; no app | Engineers on one vessel use it for 2 weeks; we look at how many readings come with photos |
| 1. Server | Capture API, pairing page, data model, QR labels; tests | Feature tests for every rule in section 5 and the retry in 6.2 |
| 2. Android pilot | App on 2–3 phones on one vessel | A full round on board with Wi-Fi off and on; readings match the meters; no duplicates |
| 3. Fleet | All vessels; iPhone build | Readings per vessel per week (from `pms_counter_readings.source`) |
| 4. Later | See section 12 | |

**Measures** (from `source` and `created_at`):
- readings per vessel per week, before and after;
- share of readings taken by photo, and how often the phone's reading was
  corrected (`phone_corrected`), per meter type;
- counters not read for more than 30 days.

---

## 12. Later uses of the same app

The pairing, sign-in, queue and photo pipeline are the expensive part. Once
they exist, these are small additions:

1. **Job completion from the phone:** mark a PMS job done with a photo, the
   condition and remarks.
2. **Defect report:** a photo and a voice note, read ashore after sync.
3. **Stock:** scan a part's label to record consumption or receipt.
4. **Certificates:** photograph a new certificate; the office's AI reads the
   dates and authority after sync.
5. **A second check ashore:** a stronger model ashore re-reads meter photos
   after sync and flags readings that do not match their photo.

---

## 13. Open questions

| # | Question | Why it matters |
|---|---|---|
| CA-1 | Which vessels already have a crew Wi-Fi access point that could join the vessel server's network? | Section 2.1; the cost and effort per ship |
| CA-2 | Are personal phones allowed, or only company phones? | Distribution (section 9) and the "lost phone" procedure |
| CA-3 | Which roles may pair phones? Proposal: Master, Chief Engineer, super admin | Section 8 |
| CA-4 | How many meter types are there, and are any seven-segment LCD or mechanical drums? | Whether the on-phone reading needs the extra model (section 9) |
| CA-5 | Should the date be allowed to differ from today on the phone, or always today? | Section 3.1; simpler if always today |
| CA-6 | Default for "not read in N days" in the round list | Section 3.3 |
| CA-7 | Should a reading taken by photo be marked in the office reports? | Section 7 `source` |
