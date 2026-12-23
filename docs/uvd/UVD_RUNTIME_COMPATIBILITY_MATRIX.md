# FinAI UVD V4.2 — Runtime Compatibility Matrix

| Funkcionalnost | WEB (`WebLayoutRuntime`) | Mobile (odzivni WEB) | Windows (`UvdRuntimeApplier`) |
| --- | --- | --- | --- |
| Grid (cols/rows/gap/cell merge) | Podprto | Odzivni prelom `<1100px` | `TableLayoutPanel` (col/row/span) |
| Stack / Flex | Podprto | Podprto | `FlowLayoutPanel` |
| Split | Podprto (`splitRatio`) | Odzivni prelom `<1100px` | `SplitContainer` (`SplitterDistance`) |
| Dock | Podprto (`dockZone`) | Podprto | `Control.Dock` (`Top/Bottom/Left/Right/Fill`) |
| Tabs | Podprto (`role="tablist"`) | Podprto | `TabControl` |
| Bounded Absolute | Podprto (clamped `[0%,95%]`) | Omejena uporabnost | Ni aktivno (namerno omejeno) |
| Meniji / Orodne vrstice | `issued.toolbar` reža | Podprto | `MenuStrip`, `ToolStrip` |
| Tabele / Obrazci | Realni `IssuedInvoicesWorkspace` | Podprto | `DataGridView`, `Label`, `Button`, `TextBox` (samo stil), `ComboBox`, `CheckBox` (samo napis/stil) |
| Poslovne vrednosti (`Checked`, `TextBox.Text`) | Prepovedano (SEC11) | Prepovedano (SEC11) | Prepovedano (SEC11) |
| Takojšnja aktivacija brez ponovnega zagona | React state / reload | React state / reload | `FileSystemWatcher` + `BeginInvoke` |
| Offline delovanje | Static export | PWA predpomnilnik | Polno offline (`FinAI.UvdStudio.exe`) |
| DPI 125 % / 150 % | CSS / responsive | Viewport scaling | Koda: `DeviceDpi / 96f` (fizični QA še ni izveden) |
