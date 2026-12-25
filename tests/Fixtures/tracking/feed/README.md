# Tracking feed fixtures

Austrian Post's tracking feed ("Trackingdaten an Kunden", XML, version 2) had no account and no real file yet when these fixtures were written. They follow the schema `TrackingEventV2.xsd` and the layout of the example in Austrian Post's description, version 2.1, with fictional values: debtor `0000000000`, parcel numbers `00000000000001` to `00000000000003`, the recipient `Test Recipient`.

- `POSTAG_0000000000_20260302110801_TE.xml`: one batch with three events. The first has every element of the schema; the second has no `ParcelEventId`, empty elements and a remark of only spaces; the third has `AV` as its reason code and `ZU` as its step.
- `POSTAG_0000000000_20260302120801_TE.xml`: a file without new events, a header with `EventCount` 0.
- `POSTTRACK_0000000000_20261215104009_TE.xml`: a real file of the live feed, with the debtor number in its name replaced by `0000000000` and its contents unchanged: a UTF-8 byte order mark, no XML declaration, no line break, an empty `DebitorPayer` and `Customer`, and `EventCount` 0. It holds no personal data. Keep its bytes as they are.

The tests in `tests/Feature/Tracking/Feed` build the other cases from these files, such as UTF-16, several batches, missing elements and a 20,000-event file. When a real file arrives, add it here, anonymized, as an additional test.
