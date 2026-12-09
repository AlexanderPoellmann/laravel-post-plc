# PLC sandbox fixtures

Requests and responses recorded on 2026-12-09 in the PLC sandbox (`https://abn-plc.post.at/DataService/Post.Webservice/ShippingService.svc/secure`), with the package's `SoapPlcTransport` on the bundled WSDL and tracing enabled. Each request was made once. Every shipment that received tracking codes was canceled in the same session.

Calls 1–11 come from the first session, and calls 12–19 from a second session on the same day, which examined the error records that an `errorCode` response leaves in PLC.

All names, addresses, email addresses and phone numbers are fictional. The shipment numbers (`SBX-20261209-NN`, `SBX-20261209-E1`, `SBX-20261209-E2`) were sent as `Number`, so that each shipment could be canceled by number.

## Anonymization

- `ClientID` / `clientID` → `123456`, `OrgUnitID` / `orgUnitID` → `654321`, `OrgUnitGuid` / `orgUnitGuid` → `00000000-0000-0000-0000-000000000001`. The credentials were replaced in memory, before anything was written.
- Tracking codes issued by PLC were replaced by fakes of the same length, consistently across all files, so that each import still matches its cancellation. The sequence continues across both sessions, so no fake appears twice:
  - 22-digit codes (`NumberTypeID` 213): `10` + `00000` + an 8-digit sequence + the original service and postcode digits (positions 16–21) + check digit `0`.
  - 24-digit codes (`NumberTypeID` 122201): `0100` + a 15-digit sequence + the recipient's (fictional) postcode.
- Base64 label data (`pdfData`) was replaced by `JVBERi0xLjQK` (`%PDF-1.4`), keeping the element. No other label or document element carried data.
- Nothing else was changed: whitespace, namespaces and `i:nil` attributes are as PLC sent them.

## Files

`NN-<operation>-<variant>.request.xml` is the SOAP request the package sent; `.response.xml` is the PLC response.

"Raw payload" means that the request was passed to `PlcTransport::call()` as an array, without the builder and the validators, which would have changed or rejected it.

| Call | Files | What was sent | PLC response |
|---|---|---|---|
| 1 | `01-GetAllowedServicesForCountry-AT` | `countryList` AT | 5 products |
| 2 | `02-GetAllowedServicesForCountry-DE` | `countryList` DE | 3 products |
| 3 | `03-ImportShipment-at-1-parcel` | product 10, 1 parcel 1.2 kg, PDF A5 | 1 code per parcel, PDF |
| 4 | `04-ImportShipment-at-2-parcels` | as 3, 2 parcels (1.2 kg, 3.4 kg) | 1 code per parcel, one PDF |
| 5 | `05-ImportShipment-dates-space` | as 3, as a raw payload with `ShippingDateTimeFrom`/`To` `2026-12-10 13:00:00` / `17:00:00` | SOAP fault `a:DeserializationFailed`, HTTP 500 |
| 6 | `06-ImportShipment-dates-t` | as 5, with `2026-12-10T13:00:00` / `T17:00:00` | 1 code, PDF |
| 7 | `07-ImportShipment-de-return-fields` | product 45 to DE, 1 parcel, as a raw payload with `ReturnModeID` 2, `ReturnDays` 5, `ReturnOptionID` 1 | 2 codes for the parcel (122201, 213), PDF |
| 8 | `08-ImportShipment-invalid-product` | as 3, product 999 | `errorCode` `SN#10035`, empty `ColloCodeList`, an error label in `pdfData` |
| 9 | `09-ImportShipment-return-label` | product 28 (Retourpaket) through `ReturnLabelService::createLabel()` | 1 code, PDF |
| 10 | `10-GetAvailableTimeWindowsForPickupOrder-shipper` | shipper address | 5 time windows |
| 11 | `11-CancelShipments-03`, `-04`, `-06`, `-07`, `-09` | one `CancelShipmentRow` per shipment of calls 3, 4, 6, 7 and 9, with all its codes | `CancelSuccessful` true |
| 12 | `12-ImportShipment-error-record-e1` | as 8, `Number` `SBX-20261209-E1` | as 8: `SN#10035`, no codes, an error label. PLC keeps a shipment without a code under E1 |
| 13 | `13-CancelShipments-e1-empty-list` | `Number` `SBX-20261209-E1`, as a raw payload with an empty `ColloCodeList` | `CancelSuccessful` false, `SN#10020` "Es wurde keine Sendung mit den übergebenen Parametern gefunden." |
| 14 | `14-CancelShipments-e1-omitted-list` | as 13, without `ColloCodeList` | as 13 |
| 15 | `15-ImportShipment-e1-resend-valid` | as 3, `Number` `SBX-20261209-E1` | 1 code, PDF. PLC lists a second shipment under E1, and the error record stays |
| 16 | `16-ImportShipment-error-record-e2` | as 8, `Number` `SBX-20261209-E2` | as 12 |
| 17 | `17-ImportShipment-e2-resend-valid` | as 3, `Number` `SBX-20261209-E2`, without canceling first | 1 code, PDF. PLC lists a second shipment under E2, and the error record stays |
| 18, 19 | `18-CancelShipments-e1`, `19-CancelShipments-e2` | one `CancelShipmentRow` each for the shipments of calls 15 and 17, with their codes | `CancelSuccessful` true |

`tests/Contract/SandboxResponseTest.php` reads these files.
