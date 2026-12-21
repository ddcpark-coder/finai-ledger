// UVD V4.1 VD-SP04 — Standalone Windows desktop shell hosting:
// 1. Offline WebView2 visual designer (bundled static export at https://uvd.finai.local/uvd/)
// 2. Native WinForms Layout Adapter playground (menus, toolbars, forms, tables) preserving events
// 3. Encrypted local config storage (DPAPI), version history, import/export, DPI & theme controls.

using System.Drawing;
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
    private int _currentRevision;
    private string _activeProfileId = "prof-default";

    private readonly Panel _nativeCanvas = new() { Dock = DockStyle.Fill, BackColor = Color.FromArgb(13, 27, 43) };
    private readonly Label _sampleFormLabel = new() { Text = "Obrazec (demo)", AutoSize = false, ForeColor = Color.White };
    private readonly TextBox _sampleFormInput = new() { Text = "Sintetični vnos" };
    private readonly DataGridView _sampleTable = new() { ReadOnly = true, AllowUserToAddRows = false };
    private readonly Button _sampleActionBtn = new() { Text = "Dogodek ohranjen" };

    public MainForm()
    {
        Text = "FinAI Universal Visual Designer V4.2 RC04 (razvojna nepodpisana izdaja)";
        Width = 1280;
        Height = 820;
        MinimumSize = new Size(920, 620);

        var resolvedId = RuntimeIdentityProvider.ResolveCurrent();
        _identity = new UvdHostIdentity(
            TenantId: resolvedId.TenantId,
            UserId: resolvedId.UserId,
            Role: "designer",
            Permissions: new HashSet<string>(StringComparer.Ordinal) { "uvd.read", "uvd.customize", "uvd.publish" },
            Verified: true);

        _bridge = new UvdWebView2Bridge(
            loadDraft: key => _store.LoadLatestValid(_identity.TenantId, key),
            saveDraft: (key, json) =>
            {
                var res = _store.SaveRevision(_identity.TenantId, key, json, _currentRevision, _identity.UserId, "WebView2 save");
                if (res.Ok) _currentRevision = res.Revision;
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

        RefreshProfileCombo();
        UpdateDpiIndicator();
        DpiChanged += (_, _) => UpdateDpiIndicator();
        Load += async (_, _) => await InitializeOfflineWebViewAsync();
        ApplyTheme();
    }

    private void BuildProfileManagerToolbar()
    {
        var bar = new ToolStrip { GripStyle = ToolStripGripStyle.Hidden };
        bar.Items.Add(new ToolStripLabel("Profil:"));
        _profileCombo.SelectedIndexChanged += (_, _) =>
        {
            if (_profileCombo.SelectedItem is ProfileComboItem item)
                _activeProfileId = item.Id;
        };
        bar.Items.Add(_profileCombo);
        bar.Items.Add("Nov", null, (_, _) =>
        {
            var created = _profileStore.CreateProfile(_identity.TenantId, _identity.UserId, $"Profil {DateTime.Now:HH:mm:ss}", "{\"schemaVersion\":\"4.1.0\",\"theme\":\"dark\",\"locale\":\"sl\"}");
            _activeProfileId = created.Id;
            RefreshProfileCombo();
            UpdateStatus($"Ustvarjen profil: {created.Name}");
        });
        bar.Items.Add("Podvoji", null, (_, _) =>
        {
            var dup = _profileStore.DuplicateProfile(_identity.TenantId, _identity.UserId, _activeProfileId);
            if (dup is not null)
            {
                _activeProfileId = dup.Id;
                RefreshProfileCombo();
                UpdateStatus($"Podvojen profil: {dup.Name}");
            }
        });
        bar.Items.Add("Privzeti", null, (_, _) =>
        {
            if (_profileStore.SetDefault(_identity.TenantId, _identity.UserId, _activeProfileId))
            {
                RefreshProfileCombo();
                UpdateStatus("Privzeti profil nastavljen.");
            }
        });
        bar.Items.Add("Izbriši", null, (_, _) =>
        {
            if (_profileStore.DeleteProfile(_identity.TenantId, _identity.UserId, _activeProfileId))
            {
                _activeProfileId = _profileStore.GetActive(_identity.TenantId, _identity.UserId).Id;
                RefreshProfileCombo();
                UpdateStatus("Profil izbrisan.");
            }
            else
            {
                UpdateStatus("Zadnjega profila ni mogoče izbrisati.");
            }
        });
        bar.Items.Add(new ToolStripSeparator());
        bar.Items.Add("Izvozi .uvdprofile", null, (_, _) =>
        {
            using var dlg = new SaveFileDialog { Filter = "UVD Profile (*.uvdprofile)|*.uvdprofile", FileName = "finai-layout.uvdprofile" };
            if (dlg.ShowDialog(this) != DialogResult.OK) return;
            _profileStore.ExportProfileFile(_identity.TenantId, _activeProfileId, dlg.FileName);
            UpdateStatus("Profil izvožen v .uvdprofile.");
        });
        bar.Items.Add("Uvozi .uvdprofile", null, (_, _) =>
        {
            using var dlg = new OpenFileDialog { Filter = "UVD Profile (*.uvdprofile;*.json)|*.uvdprofile;*.json" };
            if (dlg.ShowDialog(this) != DialogResult.OK) return;
            var res = _profileStore.ImportProfileFile(_identity.TenantId, _identity.UserId, dlg.FileName);
            if (res.Ok && res.Entry is not null)
            {
                _activeProfileId = res.Entry.Id;
                RefreshProfileCombo();
                UpdateStatus($"Uvožen profil: {res.Entry.Name}");
            }
            else
            {
                UpdateStatus($"Uvoz zavrnjen: {res.Error}");
            }
        });
        bar.Items.Add("Aktiviraj v FinAI (A)", null, (_, _) =>
        {
            var active = _profileStore.GetActive(_identity.TenantId, _identity.UserId);
            var res = ProfileToWinFormsConverter.WriteAtomic(
                _identity.TenantId,
                _identity.UserId,
                "finai.windows.main_window",
                active.Name,
                active.PayloadJson,
                _darkTheme ? "dark" : "light",
                mode: "A");
            UpdateStatus(res.Ok
                ? $"Profil '{active.Name}' aktiviran v FinAI (A · {res.ControlCount} kontrol · SHA256 {res.Sha256[..10]}…)."
                : $"Aktivacija zavrnjena: {res.Error}");
        });
        bar.Items.Add("Objavi sistemski (B)", null, (_, _) =>
        {
            if (!_identity.Permissions.Contains("uvd.publish"))
            {
                UpdateStatus("Zavrnjeno: manjka dovoljenje uvd.publish.");
                return;
            }
            var active = _profileStore.GetActive(_identity.TenantId, _identity.UserId);
            var res = ProfileToWinFormsConverter.WriteAtomic(
                _identity.TenantId,
                _identity.UserId,
                "finai.windows.main_window",
                active.Name,
                active.PayloadJson,
                _darkTheme ? "dark" : "light",
                mode: "B",
                publisherRole: _identity.Role,
                publisherPermissions: _identity.Permissions);
            UpdateStatus(res.Ok
                ? $"Sistemski profil '{active.Name}' objavljen (B · {res.ControlCount} kontrol · SHA256 {res.Sha256[..10]}…)."
                : $"Objava zavrnjena: {res.Error}");
        });
        bar.Items.Add("Povrni (A)", null, (_, _) =>
        {
            var ok = ProfileToWinFormsConverter.RollbackLastValid(_identity.TenantId, _identity.UserId, "finai.windows.main_window", mode: "A");
            UpdateStatus(ok ? "Obnovljen zadnji veljavni osebni profil (A)." : "Ni predhodne varnostne kopije za povrnitev.");
        });
        Controls.Add(bar);
    }

    private sealed record ProfileComboItem(string Id, string Label)
    {
        public override string ToString() => Label;
    }

    private void RefreshProfileCombo()
    {
        _profileCombo.Items.Clear();
        var list = _profileStore.ListProfiles(_identity.TenantId, _identity.UserId);
        foreach (var p in list)
        {
            var label = $"{(p.IsDefault ? "★ " : "")}{p.Name} (rev.{p.Revision})";
            var item = new ProfileComboItem(p.Id, label);
            _profileCombo.Items.Add(item);
            if (p.Id == _activeProfileId) _profileCombo.SelectedItem = item;
        }
        if (_profileCombo.SelectedIndex < 0 && _profileCombo.Items.Count > 0)
            _profileCombo.SelectedIndex = 0;
    }

    private void BuildMenuAndToolbar()
    {
        var menu = new MenuStrip();
        var fileMenu = new ToolStripMenuItem("Datoteka");
        fileMenu.DropDownItems.Add("Uvozi JSON…", null, (_, _) => ImportConfig());
        fileMenu.DropDownItems.Add("Izvozi JSON…", null, (_, _) => ExportConfig());
        fileMenu.DropDownItems.Add("Obnovi zadnjo veljavno", null, (_, _) => RecoverLatest());
        fileMenu.DropDownItems.Add(new ToolStripSeparator());
        fileMenu.DropDownItems.Add("Izhod", null, (_, _) => Close());

        var viewMenu = new ToolStripMenuItem("Pogled");
        viewMenu.DropDownItems.Add("Preklopi temo (svetla/temna)", null, (_, _) => { _darkTheme = !_darkTheme; ApplyTheme(); });
        viewMenu.DropDownItems.Add("Preklopi jezik (SL/EN)", null, (_, _) => ToggleLocale());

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
        toolbar.Items.Add("Široka postavitev", null, (_, _) => ApplyPreset(false));
        toolbar.Items.Add("Kompaktna postavitev", null, (_, _) => ApplyPreset(true));
        toolbar.Items.Add("Skrij/prikaži tabelo", null, (_, _) =>
        {
            adapter.TryApplyPlacement(new("invoiceTable", 20, 100, 760, 220, !_sampleTable.Visible), out _);
        });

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

    private void ImportConfig()
    {
        using var dialog = new OpenFileDialog { Filter = "JSON (*.json)|*.json" };
        if (dialog.ShowDialog(this) != DialogResult.OK) return;
        var res = _store.ImportFromFile(_identity.TenantId, "default", dialog.FileName, _currentRevision, _identity.UserId);
        if (res.Ok) _currentRevision = res.Revision;
        UpdateStatus(res.Ok ? $"Uvoženo kot rev. {res.Revision}" : $"Uvoz zavrnjen: {res.Error}");
    }

    private void ExportConfig()
    {
        using var dialog = new SaveFileDialog { Filter = "JSON (*.json)|*.json", FileName = "uvd-layout-export.json" };
        if (dialog.ShowDialog(this) != DialogResult.OK) return;
        var ok = _store.ExportToFile(_identity.TenantId, "default", dialog.FileName);
        UpdateStatus(ok ? "Konfiguracija izvožena." : "Ni shranjene konfiguracije za izvoz.");
    }

    private void RecoverLatest()
    {
        var json = _store.LoadLatestValid(_identity.TenantId, "default");
        UpdateStatus(json is not null ? $"Obnovljena zadnja veljavna konfiguracija ({json.Length} znakov)." : "Ni zadnje veljavne konfiguracije.");
    }

    private void ToggleLocale()
    {
        _locale = _locale == "sl" ? "en" : "sl";
        _sampleFormLabel.Text = _locale == "en" ? "Form (demo)" : "Obrazec (demo)";
        _sampleActionBtn.Text = _locale == "en" ? "Event preserved" : "Dogodek ohranjen";
        UpdateStatus(_locale == "en" ? "Language switched to EN" : "Jezik preklopljen na SL");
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
