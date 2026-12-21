# UVD V4.1 VD-SP02 — Windows prototipi (PoC)

- **`UvdNativeLayoutAdapter.cs`**: WinForms prototip za varno spreminjanje položaja, velikosti in vidnosti **izključno dovoljenih** kontrol brez posegov v poslovno logiko. Vključuje pomočnik za skaliranje DPI (`ScaleForDpi` za 100 %, 125 %, 150 %) in omejevanje znotraj meja vsebnika.
- **`UvdWebView2Bridge.cs`**: Offline WebView2 prototip z virtualnim gostiteljem `https://uvd.finai.local/` (`CoreWebView2HostResourceAccessKind.DenyCors`), strogim preverjanjem izvora (`AllowedOrigin`), omejenim seznamom sporočil (`uvd:ping`, `uvd:loadDraft`, `uvd:saveDraft`) in omejitvijo velikosti `256 KiB` UTF-8.

## Omejitev okolja
To oddaljeno okolje je Linux (Ubuntu 24.04) brez fizičnega namizja Windows in brez Microsoft Edge WebView2 Runtime, zato vizualno preverjanje DPI skaliranja (125 % / 150 %) in zagon WebView2 nista bila izvedena lokalno. Oba prototipa sta ločena od `EIntegrator.Desktop.csproj`, da ne posegata v obstoječo namestitveno cevovodsko gradnjo FinAI.
