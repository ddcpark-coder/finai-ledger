# FinAI UVD V4.2 — User & Administrator Guide (SL / EN)

## SL — Kratka navodila za uporabnike
- **Studio in profili (`/uvd/`):** oblikovanje postavitve (Grid/Stack/Flex/Split/Dock/Tabs), urejanje profilov (nov, shrani, podvoji, izvozi/uvozi `.uvdprofile`), svetla/temna tema, SL/EN.
- **Center implementacije (`/uvd/implementation/`):**
  - **Način A (Osebno):** takojšnja lokalna aktivacija profila za izbrani zaslon.
  - **Način B (Sistemsko):** centralna distribucija za podjetje/vlogo (zahteva `uvd.publish`, spoštuje zaklepe).
  - **Način C (Razvojno):** priprava paketa SHA-256 za GitHub PR (`blocked_no_scoped_token` brez omejenega žetona).
- **Univerzalni projekti (`/uvd/projects/`):** registracija sintetičnih projektov, read-only analiza React/TS komponent, predlogi pogodb Adapter SDK in izvoz projektnih paketov.
- **Povrnitev in Safe Mode:** gumb `Povrni` obnovi zadnjo veljavno konfiguracijo; ob napaki se aplikacija samodejno vrne v varen privzeti prikaz.

## EN — Quick User Guide
- **Studio & Profiles (`/uvd/`):** visual layout editing, unlimited profiles, `.uvdprofile` import/export, dark/light theme, SL/EN.
- **Implementation Center (`/uvd/implementation/`):** Mode A (Personal instant activation), Mode B (System controlled distribution requiring `uvd.publish`), Mode C (Development SHA-256 PR bundle — honestly reports `blocked_no_scoped_token` without a scoped write token).
- **Universal Projects (`/uvd/projects/`):** register synthetic sandbox projects, run read-only React/TS component discovery, generate typed Adapter SDK contracts, and export project bundles.
- **Recovery & Safe Mode:** use `Rollback` to restore the previous valid revision; corrupted or unverified files automatically fall back to `.last-valid` or safe built-in defaults.
