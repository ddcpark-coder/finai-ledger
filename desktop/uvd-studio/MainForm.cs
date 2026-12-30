// UVD V4.1 VD-SP04 — Standalone Windows desktop shell hosting:
// 1. Offline WebView2 visual designer (bundled static export at https://uvd.finai.local/uvd/)
// 2. Native WinForms Layout Adapter playground (menus, toolbars, forms, tables) preserving events
// 3. Encrypted local config storage (DPAPI), version history, import/export, DPI & theme controls.

using System.Drawing;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Security.Cryptography;
using System.Text;
using System.Windows.Forms;
using EIntegrator.Desktop.Uvd;
using Microsoft.Web.WebView2.Core;
using Microsoft.Web.WebView2.WinForms;

namespace FinAI.UvdStudio;

public sealed class MainForm : Form
{
    private readonly WebView2 _webView = new() { Dock = DockStyle.Fill };
    private readonly TabControl _tabs = new() { Dock = DockStyle.Fill };
    private readonly StatusStrip _statusStrip = new();
    private readonly ToolStripStatusLabel _statusLabel = new("Pripravljeno (offline, sintetični podatki)");
    private readonly ToolStripStatusLabel _dpiLabel = new("DPI: 96 (100 %)");
    private readonly EncryptedConfigStore _store = new();
    private readonly ProfileStore _profileStore = new();
    private readonly ToolStripComboBox _profileCombo = new() { DropDownStyle = ComboBoxStyle.DropDownList, Width = 200 };
    private readonly UvdHostIdentity _identity;
    private readonly UvdWebView2Bridge _bridge;

    private bool _darkTheme = true;
    private string _locale = "sl";
    private bool _refreshingProfiles;
    private bool _compact;
    private UvdProfileEntry? _activeProfile;
    private Action<bool>? _applyNativePreset;
    private string _activeProfileId = string.Empty;

    private readonly Panel _nativeCanvas = new() { Dock = DockStyle.Fill, BackColor = Color.FromArgb(13, 27, 43) };
    private readonly Label _sampleFormLabel = new() { Text = "Obrazec (demo)", AutoSize = false, ForeColor = Color.White };
    private readonly TextBox _sampleFormInput = new() { Text = "Sintetični vnos" };
    private readonly DataGridView _sampleTable = new() { ReadOnly = true, AllowUserToAddRows = false };
    private readonly Button _sampleActionBtn = new() { Text = "Dogodek ohranjen" };

    public MainForm()
    {
        Text = "FinAI Universal Visual Designer 4.5.0 RC08 (razvojna nepodpisana izdaja)";
        Width = 1280;
        Height = 820;
        MinimumSize = new Size(920, 620);

        var resolvedId = RuntimeIdentityProvider.ResolveCurrent();
        // OS-local synthetic studio is independent from FinAI authorization.
        // Never allow an environment-variable identity hint to select another catalog.
        var tenantId = resolvedId.Authenticated ? resolvedId.TenantId : "local-uvd-workstation";
        var userId = resolvedId.Authenticated ? resolvedId.UserId :
            System.Security.Principal.WindowsIdentity.GetCurrent().User?.Value
                ?? throw new InvalidOperationException("Manjka lokalna identiteta Windows.");
        _identity = new UvdHostIdentity(
            TenantId: tenantId,
            UserId: userId,
            Role: resolvedId.Authenticated ? resolvedId.Role : "local-synthetic",
            Permissions: new HashSet<string>(StringComparer.Ordinal) { "uvd.read", "uvd.customize" },
            Verified: resolvedId.Authenticated);

        string DraftKey(string key) => Convert.ToHexString(SHA256.HashData(
            Encoding.UTF8.GetBytes(JsonSerializer.Serialize(new[] { _identity.TenantId, _identity.UserId, key }))));
        _bridge = new UvdWebView2Bridge(
            loadDraft: key => _store.LoadLatestValid("scoped", DraftKey(key)),
            saveDraft: (key, json) =>
            {
                var scoped = DraftKey(key);
                var revision = _store.GetHistory("scoped", scoped).LastOrDefault()?.Revision ?? 0;
                var res = _store.SaveRevision("scoped", scoped, json, revision, _identity.UserId, "WebView2 save");
                UpdateStatus(res.Ok ? $"Shranjeno (rev. {res.Revision}, DPAPI šifrirano)" : $"Napaka: {res.Error}");
            },
            identity: _identity);

        BuildMenuAndToolbar();
        BuildProfileManagerToolbar();
        BuildTabs();

        _statusStrip.Items.Add(_statusLabel);
        _statusStrip.Items.Add(new ToolStripStatusLabel { Spring = true });
        _statusStrip.Items.Add(_dpiLabel);

        Controls.Add(_tabs);
        Controls.Add(_statusStrip);

        TryProfileAction(RefreshProfileCombo);
        UpdateDpiIndicator();
        DpiChanged += (_, _) => UpdateDpiIndicator();
        Load += async (_, _) => await InitializeOfflineWebViewAsync();
        ApplyTheme();
    }

    private void TryProfileAction(Action action)
    {
        try { action(); }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or InvalidOperationException or CryptographicException or JsonException or ArgumentException)
        { UpdateStatus($"Profil ni spremenjen: {ex.Message}"); }
    }

    private void BuildProfileManagerToolbar()
    {
        var bar = new ToolStrip { GripStyle = ToolStripGripStyle.Hidden };
        bar.Items.Add(new ToolStripLabel("Osebni profil:"));
        _profileCombo.SelectedIndexChanged += (_, _) =>
        {
            if (_refreshingProfiles || _profileCombo.SelectedItem is not ProfileComboItem item) return;
            TryProfileAction(() =>
            {
                if (!_profileStore.SetActive(_identity.TenantId, _identity.UserId, item.Id))
                    throw new InvalidOperationException("Profil ni dostopen.");
                RefreshProfileCombo();
                UpdateStatus($"Izbran in trajno shranjen profil: {_activeProfile?.Name}.");
            });
        };
        bar.Items.Add(_profileCombo);
        var add = new ToolStripDropDownButton("Nov (predloga)");
        // Seven native presentation presets. They do not create or alter business data.
        var presets = new (string Name, string Theme, string Density)[]
        {
            ("Privzeti", "dark", "comfortable"),
            ("Računovodstvo", "light", "compact"),
            ("Vodstvo", "light", "comfortable"),
            ("Komerciala", "dark", "comfortable"),
            ("Proizvodnja", "dark", "compact"),
            ("Minimalistični", "light", "compact"),
            ("Napredni analitični", "dark", "comfortable"),
        };
        foreach (var preset in presets)
            add.DropDownItems.Add(preset.Name, null, (_, _) => TryProfileAction(() =>
            {
                _profileStore.CreateProfile(_identity.TenantId, _identity.UserId, $"{preset.Name} {DateTime.Now:HH:mm:ss}",
                    JsonSerializer.Serialize(new { schemaVersion = "4.1.0", template = preset.Name, theme = preset.Theme, locale = "sl", density = preset.Density }));
                RefreshProfileCombo();
                UpdateStatus($"Ustvarjen osebni profil: {_activeProfile?.Name}.");
            }));
        bar.Items.Add(add);
        bar.Items.Add("Podvoji", null, (_, _) => TryProfileAction(() =>
        {
            if (_profileStore.DuplicateProfile(_identity.TenantId, _identity.UserId, _activeProfileId) is null)
                throw new InvalidOperationException("Profil ni dostopen.");
            RefreshProfileCombo();
        }));
        bar.Items.Add("Privzeti", null, (_, _) => TryProfileAction(() =>
        {
            if (_profileStore.SetDefault(_identity.TenantId, _identity.UserId, _activeProfileId)) RefreshProfileCombo();
        }));
        bar.Items.Add("Izbriši", null, (_, _) => TryProfileAction(() =>
        {
            if (MessageBox.Show(this, "Izbrišem izbrani osebni profil in njegovo zgodovino?", "Izbris profila",
                MessageBoxButtons.YesNo, MessageBoxIcon.Warning) != DialogResult.Yes) return;
            if (!_profileStore.DeleteProfile(_identity.TenantId, _identity.UserId, _activeProfileId))
                throw new InvalidOperationException("Zadnjega profila ni mogoče izbrisati ali profil ni dostopen.");
            RefreshProfileCombo();
        }));
        var more = new ToolStripDropDownButton("Varnost in prenos");
        more.DropDownItems.Add("Izvozi .uvdprofile", null, (_, _) => TryProfileAction(ExportProfile));
        more.DropDownItems.Add("Uvozi .uvdprofile", null, (_, _) => TryProfileAction(ImportProfile));
        more.DropDownItems.Add("Zgodovina / obnovi revizijo", null, (_, _) => TryProfileAction(RecoverProfile));
        more.DropDownItems.Add("Aktiviraj v FinAI (A)", null, (_, _) => TryProfileAction(() =>
        {
            // Standalone OS fallback cannot authorize FinAI activation.
            var identity = RuntimeIdentityProvider.ResolveCurrent();
            if (!_identity.Verified || !identity.Authenticated || identity.TenantId != _identity.TenantId || identity.UserId != _identity.UserId)
                throw new InvalidOperationException("Aktivacija v FinAI zahteva preverjeno sejo. Lokalno urejanje deluje brez nje.");
            var active = _profileStore.GetActive(_identity.TenantId, _identity.UserId);
            var res = ProfileToWinFormsConverter.WriteAtomic(_identity.TenantId, _identity.UserId,
                "finai.windows.main_window", active.Name, active.PayloadJson, _darkTheme ? "dark" : "light", mode: "A");
            UpdateStatus(res.Ok ? $"Profil aktiviran (A · {res.ControlCount} kontrol)." : $"Aktivacija zavrnjena: {res.Error}");
        }));
        more.DropDownItems.Add(new ToolStripMenuItem("Objavi sistemski (B) — potreben zaupanja vreden podpis") { Enabled = false });
        more.DropDownItems.Add(new ToolStripMenuItem("Način C — potreben namenski dostop") { Enabled = false });
        more.DropDownItems.Add("Povrni aktivacijo FinAI (A)", null, (_, _) => TryProfileAction(() =>
        {
            var identity = RuntimeIdentityProvider.ResolveCurrent();
            if (!_identity.Verified || !identity.Authenticated || identity.TenantId != _identity.TenantId || identity.UserId != _identity.UserId)
                throw new InvalidOperationException("Povrnitev v FinAI zahteva preverjeno sejo.");
            var ok = ProfileToWinFormsConverter.RollbackLastValid(_identity.TenantId, _identity.UserId, "finai.windows.main_window", mode: "A");
            UpdateStatus(ok ? "Obnovljen zadnji veljavni osebni profil (A)." : "Ni predhodne varnostne kopije za povrnitev.");
        }));
        bar.Items.Add(more);
        Controls.Add(bar);
    }

    private sealed record ProfileComboItem(string Id, string Label)
    {
        public override string ToString() => Label;
    }

    private void RefreshProfileCombo()
    {
        var active = _profileStore.GetActive(_identity.TenantId, _identity.UserId);
        var list = _profileStore.ListProfiles(_identity.TenantId, _identity.UserId);
        _refreshingProfiles = true;
        try
        {
            _profileCombo.Items.Clear();
            _activeProfile = active;
            _activeProfileId = active.Id;
            foreach (var p in list)
            {
                var item = new ProfileComboItem(p.Id, $"{(p.IsDefault ? "★ " : "")}{p.Name} (rev.{p.Revision})");
                _profileCombo.Items.Add(item);
                if (p.Id == active.Id) _profileCombo.SelectedItem = item;
            }
        }
        finally { _refreshingProfiles = false; }
        using var doc = JsonDocument.Parse(active.PayloadJson);
        var root = doc.RootElement;
        string ReadSetting(string key, string fallback)
        {
            if (root.TryGetProperty(key, out var value) && value.ValueKind == JsonValueKind.String) return value.GetString()!;
            if (root.TryGetProperty("layout", out var layout) && layout.ValueKind == JsonValueKind.Object &&
                layout.TryGetProperty(key, out value) && value.ValueKind == JsonValueKind.String) return value.GetString()!;
            return fallback;
        }
        _darkTheme = ReadSetting("theme", "dark") != "light";
        _locale = ReadSetting("locale", "sl") == "en" ? "en" : "sl";
        _compact = ReadSetting("density", "comfortable") == "compact";
        ApplyTheme();
        ApplyLocale();
        _applyNativePreset?.Invoke(_compact);
    }

    private void SavePresentation(string name, string value)
    {
        TryProfileAction(() =>
        {
            var active = _activeProfile ?? throw new InvalidOperationException("Ni izbranega profila.");
            var payload = JsonNode.Parse(active.PayloadJson)!.AsObject();
            payload[name] = value;
            if (payload["layout"] is JsonObject layout) layout[name] = value;
            if (payload["deviceSettings"] is JsonObject settings && (name is "theme" or "locale")) settings[name] = value;
            var res = _profileStore.SaveProfile(_identity.TenantId, _identity.UserId, active.Id, payload.ToJsonString(), active.Revision,
                $"Sprememba videza: {name}");
            RefreshProfileCombo();
            UpdateStatus(res.Ok ? $"Videz shranjen (rev. {res.Entry!.Revision})." : $"Sprememba ni shranjena: {res.Error}.");
        });
    }

    private void BuildMenuAndToolbar()
    {
        var menu = new MenuStrip();
        var fileMenu = new ToolStripMenuItem("Datoteka");
        fileMenu.DropDownItems.Add("Uvozi profil…", null, (_, _) => TryProfileAction(ImportProfile));
        fileMenu.DropDownItems.Add("Izvozi profil…", null, (_, _) => TryProfileAction(ExportProfile));
        fileMenu.DropDownItems.Add("Zgodovina / obnovi revizijo", null, (_, _) => TryProfileAction(RecoverProfile));
        fileMenu.DropDownItems.Add(new ToolStripSeparator());
        fileMenu.DropDownItems.Add("Izhod", null, (_, _) => Close());

        var viewMenu = new ToolStripMenuItem("Pogled");
        viewMenu.DropDownItems.Add("Preklopi temo (svetla/temna)", null, (_, _) => SavePresentation("theme", _darkTheme ? "light" : "dark"));
        viewMenu.DropDownItems.Add("Preklopi jezik (SL/EN)", null, (_, _) => SavePresentation("locale", _locale == "sl" ? "en" : "sl"));
        viewMenu.DropDownItems.Add("Preklopi gostoto", null, (_, _) => SavePresentation("density", _compact ? "comfortable" : "compact"));
        menu.Items.Add(fileMenu);
        menu.Items.Add(viewMenu);
        MainMenuStrip = menu;
        Controls.Add(menu);
    }

    private void BuildTabs()
    {
        var webTab = new TabPage("WebView2 Studio (VD-SP01/03)") { Controls = { _webView } };
        var nativeTab = BuildNativeWinFormsTab();
        _tabs.TabPages.Add(webTab);
        _tabs.TabPages.Add(nativeTab);
    }

    private TabPage BuildNativeWinFormsTab()
    {
        var tab = new TabPage("WinForms Native Adapter (PoC)");
        var adapter = new UvdNativeLayoutAdapter(_nativeCanvas);

        _sampleTable.Columns.Add("number", "Številka");
        _sampleTable.Columns.Add("partner", "Partner");
        _sampleTable.Columns.Add("amount", "Znesek (EUR)");
        _sampleTable.Rows.Add("RAC-2026-0001", "Alpina Demo d.o.o.", "1.220,00 €");
        _sampleTable.Rows.Add("RAC-2026-0002", "Sava Test d.d.", "854,00 €");
        _sampleActionBtn.Click += (_, _) => UpdateStatus("Poslovni dogodek kontrole uspešno sprožen.");

        _nativeCanvas.Controls.Add(_sampleFormLabel);
        _nativeCanvas.Controls.Add(_sampleFormInput);
        _nativeCanvas.Controls.Add(_sampleActionBtn);
        _nativeCanvas.Controls.Add(_sampleTable);

        adapter.RegisterAllowedControl("formLabel", _sampleFormLabel);
        adapter.RegisterAllowedControl("formInput", _sampleFormInput);
        adapter.RegisterAllowedControl("actionBtn", _sampleActionBtn);
        adapter.RegisterAllowedControl("invoiceTable", _sampleTable);

        void ApplyPreset(bool compact)
        {
            adapter.TryApplyPlacement(new("formLabel", 20, 20, 200, 28, true), out _);
            adapter.TryApplyPlacement(new("formInput", 20, 52, compact ? 220 : 320, 30, true), out _);
            adapter.TryApplyPlacement(new("actionBtn", compact ? 255 : 360, 52, 160, 30, true), out _);
            adapter.TryApplyPlacement(new("invoiceTable", 20, 100, compact ? 520 : 760, 220, true), out _);
            UpdateStatus(compact ? "Uporabljena kompaktna WinForms postavitev." : "Uporabljena široka WinForms postavitev.");
        }

        var toolbar = new ToolStrip();
        toolbar.Items.Add("Široka postavitev", null, (_, _) => SavePresentation("density", "comfortable"));
        toolbar.Items.Add("Kompaktna postavitev", null, (_, _) => SavePresentation("density", "compact"));
        toolbar.Items.Add("Skrij/prikaži tabelo", null, (_, _) =>
        {
            adapter.TryApplyPlacement(new("invoiceTable", 20, 100, 760, 220, !_sampleTable.Visible), out _);
        });

        _applyNativePreset = ApplyPreset;
        ApplyPreset(false);
        tab.Controls.Add(_nativeCanvas);
        tab.Controls.Add(toolbar);
        return tab;
    }

    private async Task InitializeOfflineWebViewAsync()
    {
        try
        {
            var userData = Path.Combine(
                Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData),
                "e-integrator", "UvdStudio", "WebView2");
            Directory.CreateDirectory(userData);

            var env = await CoreWebView2Environment.CreateAsync(userDataFolder: userData);
            await _webView.EnsureCoreWebView2Async(env);

            var wwwroot = Path.Combine(AppContext.BaseDirectory, "wwwroot");
            if (Directory.Exists(wwwroot))
            {
                _bridge.ConfigureOfflineHost(_webView.CoreWebView2, wwwroot);
                _webView.CoreWebView2.Navigate("https://uvd.finai.local/uvd/index.html");
                UpdateStatus("Offline WebView2 povezan (https://uvd.finai.local/uvd/)");
            }
            else
            {
                UpdateStatus("Opozorilo: mapa wwwroot ni najdena — uporabite WinForms zavihek ali ponovno namestite paket.");
            }
        }
        catch (Exception ex)
        {
            UpdateStatus($"WebView2 ni dosegljiv ({ex.Message}). Preverite WebView2 Runtime ali uporabite FULL OFFLINE paket.");
        }
    }

    private void ImportProfile()
    {
        using var dialog = new OpenFileDialog { Filter = "UVD Profile (*.uvdprofile;*.json)|*.uvdprofile;*.json" };
        if (dialog.ShowDialog(this) != DialogResult.OK) return;
        var res = _profileStore.ImportProfileFile(_identity.TenantId, _identity.UserId, dialog.FileName);
        if (res.Ok) RefreshProfileCombo();
        UpdateStatus(res.Ok ? "Profil uvožen kot nova osebna kopija." : $"Uvoz zavrnjen: {res.Error}");
    }

    private void ExportProfile()
    {
        using var dialog = new SaveFileDialog { Filter = "UVD Profile (*.uvdprofile)|*.uvdprofile", FileName = "finai-layout.uvdprofile" };
        if (dialog.ShowDialog(this) != DialogResult.OK) return;
        _profileStore.ExportProfileFile(_identity.TenantId, _identity.UserId, _activeProfileId, dialog.FileName);
        UpdateStatus("Osebni profil izvožen.");
    }

    private void RecoverProfile()
    {
        var p = _activeProfile ?? throw new InvalidOperationException("Ni izbranega profila.");
        using var dialog = new Form { Text = "Obnovi revizijo profila", Width = 580, Height = 190, StartPosition = FormStartPosition.CenterParent };
        var revisions = new ComboBox { Dock = DockStyle.Top, DropDownStyle = ComboBoxStyle.DropDownList };
        foreach (var r in p.History.AsEnumerable().Reverse())
            revisions.Items.Add(new ProfileComboItem(r.Revision.ToString(), $"Rev. {r.Revision} · {r.TimestampUtc} · {r.Note}"));
        revisions.SelectedIndex = 0;
        var button = new Button { Dock = DockStyle.Bottom, Text = "Obnovi kot novo revizijo", DialogResult = DialogResult.OK };
        dialog.Controls.Add(revisions);
        dialog.Controls.Add(button);
        dialog.AcceptButton = button;
        if (dialog.ShowDialog(this) != DialogResult.OK || revisions.SelectedItem is not ProfileComboItem selected) return;
        var res = _profileStore.RestoreRevision(_identity.TenantId, _identity.UserId, p.Id, int.Parse(selected.Id), p.Revision);
        RefreshProfileCombo();
        UpdateStatus(res.Ok ? $"Profil obnovljen (nova rev. {res.Entry!.Revision})." : $"Obnova zavrnjena: {res.Error}");
    }

    private void ApplyLocale()
    {
        _sampleFormLabel.Text = _locale == "en" ? "Form (demo)" : "Obrazec (demo)";
        _sampleActionBtn.Text = _locale == "en" ? "Event preserved" : "Dogodek ohranjen";
    }

    private void ApplyTheme()
    {
        _nativeCanvas.BackColor = _darkTheme ? Color.FromArgb(13, 27, 43) : Color.FromArgb(244, 247, 251);
        _sampleFormLabel.ForeColor = _darkTheme ? Color.White : Color.FromArgb(12, 23, 48);
    }

    private void UpdateDpiIndicator()
    {
        var pct = (int)Math.Round((DeviceDpi / 96.0) * 100.0);
        _dpiLabel.Text = $"DPI: {DeviceDpi} ({pct} %) · Zasloni: {Screen.AllScreens.Length}";
    }

    private void UpdateStatus(string message) => _statusLabel.Text = message;
}

