# Tracking web service fixtures

`GetParcelDetail.json` is a real response of Austrian Post's tracking web service (`GetParcelDetail`, REST/JSON) for one domestic parcel with two events.

Replaced by fictional values:

- the customer ID (`CustomerIdentCode`);
- the shipment number (`CustomerShipmentNr`);
- the parcel number (`IdentCode` and `ReferenceIdentCode`).

Nothing else was changed: empty strings, `null` values and timestamps without an offset are as Austrian Post sent them. The response contained no name or address.

The tests in `tests/Feature/Tracking` read this file and build other responses from it, such as a shipment with two parcels. No test sends a request to Austrian Post.
