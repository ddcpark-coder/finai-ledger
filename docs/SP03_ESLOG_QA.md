# Syntax and accounting evidence for e-SLOG QA

The synthetic profile uses EUR invoices (380) and separately reconciled positive credit amounts (381). The normal invoice intake continues to reject credit notes. All examples use synthetic data.

1. In the isolated SQLite in-memory QA environment, obtain the authorized issued preview. Keep its snapshot and provide the complete ordered list of synthetic credits for that invoice.
2. Call `SyntheticEslogIssuedExport::reviewQaXml` with company, actor, invoice ID, preview snapshot, credit XML list and the two unmodified schema byte strings. The export path rechecks access and freshness. A standalone check can use `SyntheticEslogSchema::review` with synthetic XML.
3. Inspect the remaining base and VAT per rate, XML hashes, source snapshot and review digest. The review covers only the supplied history. It cannot establish that every credit in storage was supplied. The remaining gross is the amount after corrections, independent of bank settlement.
4. Each credit requires one original reference (OI) and date (384), matching seller, buyer, delivery date, original line numbers, price, unit and tax rate. The profile rejects duplicate identifiers, negative residuals and unsupported rounding residuals. It accepts at most 50 ordered credits with up to 100 lines per document.

Use the [EPOS Slovenian bundle](https://epos.si/assets/docs/e-SLOG-2.0-08-2020-SL.zip). Preserve exact bytes of `eSLOG20_INVOIC_v200.xsd` and `xmldsig-core-schema.xsd`. The QA job pins both SHA256 digests and validates on the runner. Application validation is offline, removes the external DTD from the verified signature dependency and stores only schemas in a private temporary directory during the check. Never update pins automatically.

Only the outer schema review reports XSD success. The embedded parser snapshots still describe business checks alone. No EN 16931 certification, cryptographic signature verification, posting, delivery or submission is authorized by this result.
