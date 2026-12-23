using System;
using System.Drawing;
using System.Globalization;
using System.IO;
using System.Linq;
using System.Windows.Forms;

namespace EIntegrator.Desktop;

/// <summary>
/// NEXT13C: native WinForms QA-only interface. Sensitive local passphrases,
/// SQLite3MC keys, tenant membership and recovery never enter WebView2 messages.
/// SP02 permits only confirmed synthetic local journals. No network.
/// </summary>
internal sealed class SyntheticOrdersDialog : Form
{
    private static readonly Color Surface = Color.FromArgb(13, 32, 46);
    private static readonly Color TextInk = Color.FromArgb(232, 244, 246);
    private static readonly Color Accent = Color.FromArgb(126, 222, 205);

    private readonly TextBox login = new()
    {
        Width = 155, Text = "qa.admin", AccessibleName = "Lokalna testna prijava"
    };
    private readonly TextBox phrase = new()
    {
        Width = 245, UseSystemPasswordChar = true,
        AccessibleName = "Lokalna geselna fraza"
    };
    private readonly ComboBox companies = new()
    {
        Width = 230, DropDownStyle = ComboBoxStyle.DropDownList,
        DisplayMember = "Label", AccessibleName = "Sintetično podjetje"
    };
    private readonly ComboBox skus = new()
    {
        Width = 210, DropDownStyle = ComboBoxStyle.DropDownList,
        AccessibleName = "Sintetični SKU"
    };
    private readonly NumericUpDown units = new()
    {
        Minimum = 1, Maximum = 200, Value = 3,
        Width = 80, AccessibleName = "Sintetična količina"
    };
    private readonly NumericUpDown priceCents = new()
    {
        Minimum = 1, Maximum = 10_000_000, Value = 12_500,
        DecimalPlaces = 0, ThousandsSeparator = true,
        Width = 115, AccessibleName = "Cena na kos v centih"
    };
    private readonly ListBox orders = new()
    {
        Dock = DockStyle.Fill, IntegralHeight = false,
        AccessibleName = "Šifrirani sintetični osnutki naročil"
    };
    private readonly Label message = new()
    {
        Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft,
        ForeColor = Accent, AutoEllipsis = true,
        Text = "Samo sintetični podatki. Knjiženje je lokalno in zahteva potrditev."
    };

    private readonly Button initialize = ActionButton("Ustvari testni trezor");
    private readonly Button unlock = ActionButton("Prijava");
    private readonly Button lockButton = ActionButton("Odjava");
    private readonly Button restore = ActionButton("Obnovi kopijo");
    private readonly Button export = ActionButton("Izvozi šifrirano kopijo");
    private readonly Button save = ActionButton("Shrani demo osnutek");
    private readonly Button prepareAccounts = ActionButton("Pripravi demo konta");
    private readonly Button reviewJournal = ActionButton("Preveri demo temeljnico");
    private readonly Button trialBalance = ActionButton("Bruto bilanca");
    private readonly Button journalHistory = ActionButton("Dnevnik knjiženja");
    private readonly Button dispatch = ActionButton("Prodaja iz zaloge · QA");
    private readonly Button paid = ActionButton("Plačana prodaja / pregled · QA");
    private readonly Button stockButton = ActionButton("Skladišča / LOT / serije · QA");
    private readonly Button purchaseButton = ActionButton("Nabava in obveznosti · QA");
    private readonly Button valuedStockButton = ActionButton("Vrednostna zaloga / dokumenti · QA");
    private readonly Button advanceButton = ActionButton("Prejeti avans / poravnava · QA");
    private readonly Button creditNote = ActionButton("Delni dobropis · QA");
    private readonly Button closePeriod = ActionButton("Zaprtje obdobja · QA");
    private readonly Button creditSale = ActionButton("Odloženo plačilo / poravnava · QA");
    private readonly Button paidReturn = ActionButton("Vračilo prodaje / pregled · QA");
    private readonly List<string> draftIds = new();
    private readonly Button manualTransfer = ActionButton("Izvozi demo dogodek");
    private readonly NumericUpDown journalCents = new()
    {
        Minimum = 1, Maximum = 1_000_000, Value = 12_345,
        DecimalPlaces = 0, ThousandsSeparator = true, Width = 135,
        AccessibleName = "Znesek sintetične temeljnice v centih"
    };

    private readonly System.Windows.Forms.Timer idleTimer = new() { Interval = 1000 };
    private readonly LocalSessionIdlePolicy idlePolicy = new();
    private Form? protectedDialog;
    private EncryptedLedgerStore? ledger;
    private EncryptedLedgerStore.Session? session;

    public SyntheticOrdersDialog(string? module = null)
    {
        Text = "FinAI — šifrirani sintetični osnutki in predpregled (lokalni QA)";
        MinimumSize = new Size(920, 610);
        Size = new Size(1090, 730);
        StartPosition = FormStartPosition.CenterParent;
        BackColor = Color.FromArgb(8, 23, 36);
        ForeColor = TextInk;
        Font = new Font("Segoe UI", 10);

        skus.Items.AddRange(["SYN-TAB-10070", "SYN-PRINT-0001", "SYN-ROLL-0002"]);
        skus.SelectedIndex = 0;

        var page = new TableLayoutPanel
        {
            Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 6,
            Padding = new Padding(20), BackColor = BackColor
        };
        page.RowStyles.Add(new RowStyle(SizeType.Absolute, 66));
        page.RowStyles.Add(new RowStyle(SizeType.Absolute, 95));
        page.RowStyles.Add(new RowStyle(SizeType.Absolute, 88));
        page.RowStyles.Add(new RowStyle(SizeType.Absolute, 84));
        page.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
        page.RowStyles.Add(new RowStyle(SizeType.Absolute, 46));

        var heading = new Label
        {
            Dock = DockStyle.Fill, AutoSize = false,
            Font = new Font("Segoe UI", 15, FontStyle.Bold),
            ForeColor = Accent, TextAlign = ContentAlignment.MiddleLeft,
            Text = "Šifrirani poslovni osnutki  ·  BREZ POVEZAVE"
        };

        var loginBar = new FlowLayoutPanel
        {
            Dock = DockStyle.Fill, WrapContents = true, AutoScroll = true,
            FlowDirection = FlowDirection.LeftToRight, BackColor = Surface,
            Padding = new Padding(10, 8, 10, 8)
        };
        loginBar.Controls.Add(Labeled("Lokalni uporabnik", login));
        loginBar.Controls.Add(Labeled("Geselna fraza (16+)", phrase));
        loginBar.Controls.Add(initialize);
        loginBar.Controls.Add(unlock);
        loginBar.Controls.Add(lockButton);
        loginBar.Controls.Add(restore);

        var draftBar = new FlowLayoutPanel
        {
            Dock = DockStyle.Fill, WrapContents = true, AutoScroll = true,
            FlowDirection = FlowDirection.LeftToRight, BackColor = Surface,
            Padding = new Padding(10, 8, 10, 8)
        };
        draftBar.Controls.Add(Labeled("Podjetje", companies));
        draftBar.Controls.Add(Labeled("Izmišljeni artikel", skus));
        draftBar.Controls.Add(Labeled("Količina", units));
        draftBar.Controls.Add(Labeled("Cena v centih", priceCents));
        draftBar.Controls.Add(save);
        draftBar.Controls.Add(export);

        var journalBar = new FlowLayoutPanel
        {
            Dock = DockStyle.Fill, WrapContents = true, AutoScroll = true,
            FlowDirection = FlowDirection.LeftToRight, BackColor = Surface,
            Padding = new Padding(10, 8, 10, 8)
        };
        journalBar.Controls.Add(Labeled("Znesek demo temeljnice v centih", journalCents));
        journalBar.Controls.Add(prepareAccounts);
        journalBar.Controls.Add(reviewJournal);
        journalBar.Controls.Add(trialBalance);
        journalBar.Controls.Add(journalHistory);
        journalBar.Controls.Add(manualTransfer);
        journalBar.Controls.Add(dispatch);
        dispatch.Click+=(_,_)=>Guard(ReviewDispatch,"Izberite osnutek in preverite kupca, zalogo, listino, obdobje ter pravice. Že knjižene prodaje in avansi imajo ločen tok.");
        journalBar.Controls.Add(paid);
        journalBar.Controls.Add(paidReturn);
        journalBar.Controls.Add(creditSale);
        journalBar.Controls.Add(creditNote); journalBar.Controls.Add(closePeriod); journalBar.Controls.Add(advanceButton); journalBar.Controls.Add(stockButton); journalBar.Controls.Add(valuedStockButton); journalBar.Controls.Add(purchaseButton);
        purchaseButton.Click += (_,_) => Guard(ReviewPurchases,"Nabava zavrnjena. Preverite pravice, dokument, količine, obveznost in obdobje.");
        stockButton.Click += (_,_) => Guard(()=>ReviewStock(false),"Skladiščni premik zavrnjen. Preverite količino, serijo, pravice in obdobje.");
        valuedStockButton.Click += (_,_) => Guard(()=>ReviewStock(true),"Vrednostni premik zavrnjen. Preverite ceno, LOT, pravice, obdobje in ločeno testno podjetje.");
        advanceButton.Click += (_,_) => Guard(ReviewAdvance,"Avans zavrnjen. Preverite osnutek, račun, pravice in obdobje.");
        creditNote.Click += (_,_) => Guard(ReviewCreditNote,"Dobropis zavrnjen. Preverite odprto terjatev, količino in pravice.");
        closePeriod.Click += (_,_) => Guard(ReviewPeriodClose,"Zaprtje obdobja zavrnjeno. Potrebne so skrbniške pravice.");
        creditSale.Click += (_,_) => Guard(ReviewCreditOrder,"Terjatve ni mogoče obdelati. Preverite pravice, saldo in izbrani osnutek.");
        paidReturn.Click += (_,_) => Guard(ReturnPaidOrder,"Vračilo ni bilo izvedeno. Preverite pravice in izvorno prodajo.");
        paid.Click += (_,_) => Guard(PostPaidOrder,"Preverite izbrani osnutek, pravice in predhodno knjižbo.");

        if (module is not null)
        {
            // Reuse existing purchase button for production access; all handlers retain native guards.
            Control[] selected = module switch
            {
                "ledger" => [journalCents.Parent!, prepareAccounts, reviewJournal, trialBalance, journalHistory, closePeriod],
                "sales" => [dispatch, paid, paidReturn, creditSale, creditNote],
                "stock" => [stockButton, valuedStockButton],
                "purchase" => [purchaseButton],
                "advance" => [advanceButton],
                "production" => [purchaseButton],
                _ => []
            };
            foreach (Control control in journalBar.Controls) control.Visible = selected.Contains(control);
            heading.Text = "Zaščiteni lokalni modul · " + (module switch { "ledger"=>"Računovodstvo", "sales"=>"Prodaja", "stock"=>"Zaloge", "purchase"=>"Nabava", "advance"=>"Avansi", "production"=>"Proizvodnja / nabava", _=>"QA" });
        }
        var listing = new GroupBox
        {
            Text = "Šifrirani osnutki · za lokalno knjiženje izberite en osnutek",
            Dock = DockStyle.Fill, ForeColor = TextInk,
            BackColor = Surface, Padding = new Padding(12)
        };
        orders.BackColor = Color.FromArgb(18, 43, 59);
        orders.ForeColor = TextInk;
        orders.Font = new Font("Consolas", 11);
        listing.Controls.Add(orders);

        page.Controls.Add(heading, 0, 0);
        page.Controls.Add(loginBar, 0, 1);
        page.Controls.Add(draftBar, 0, 2);
        page.Controls.Add(journalBar, 0, 3);
        page.Controls.Add(listing, 0, 4);
        page.Controls.Add(message, 0, 5);
        Controls.Add(page);

        initialize.Click += (_, _) => Guard(CreateVault, "Testnega trezorja ni mogoče ustvariti.");
        unlock.Click += (_, _) => Guard(OpenVault, "Prijava oziroma odpiranje ni uspelo.");
        lockButton.Click += (_, _) => Logout();
        restore.Click += (_, _) => Guard(RestoreBackup, "Šifrirane kopije ni mogoče obnoviti.");
        save.Click += (_, _) => Guard(SaveDraft, "Osnutek ni bil shranjen.");
        export.Click += (_, _) => Guard(ExportBackup, "Izvoz šifrirane kopije ni uspel.");
        prepareAccounts.Click += (_, _) => Guard(PreparePreviewAccounts,
            "Sintetičnih kontov ni mogoče pripraviti.");
        reviewJournal.Click += (_, _) => Guard(ReviewJournal,
            "Sintetične temeljnice ni mogoče varno preveriti.");
        journalHistory.Click += (_, _) => Guard(ShowJournalHistory, "Dnevnika ni mogoče varno prikazati.");
        trialBalance.Click += (_, _) => Guard(ShowTrialBalance, "Bruto bilance ni mogoče varno prikazati.");
        manualTransfer.Click += (_, _) => Guard(() =>
        {
            _ = ActiveCompany(); // Current native login is required.
            using var dialog = new SyntheticWindowsTransferDialog();
            ShowProtectedDialog(dialog);
        }, "Sintetičnega prenosa ni mogoče odpreti.");
        companies.SelectedIndexChanged += (_, _) =>
        {
            if (session is not null) Guard(RefreshOrders, "Pregleda osnutkov ni mogoče osvežiti.");
        };
        idleTimer.Tick += (_, _) =>
        {
            if (session is not null && idlePolicy.IsExpired(Environment.TickCount64))
            {
                Logout();
                message.Text = "Lokalna seja je bila zaklenjena po petih minutah neaktivnosti.";
            }
        };
        RegisterActivity(this);
        FormClosed += (_, _) => { Logout(); idleTimer.Dispose(); };
        UpdateControls();
    }

    private void RegisterActivity(Control control)
    {
        control.MouseDown += (_, _) => RecordActivity();
        control.KeyDown += (_, _) => RecordActivity();
        foreach (Control child in control.Controls) RegisterActivity(child);
    }

    private void RecordActivity()
    {
        if (session is null) return;
        if (!idlePolicy.TryRecordActivity(Environment.TickCount64)) Logout();
    }

    private DialogResult ShowProtectedDialog(Form dialog)
    {
        _ = ActiveCompany();
        protectedDialog = dialog;
        RegisterActivity(dialog);
        try { return dialog.ShowDialog(this); }
        finally { protectedDialog = null; }
    }

    private static Button ActionButton(string title) => new()
    {
        Text = title, Height = 44, AutoSize = true,
        AutoSizeMode = AutoSizeMode.GrowAndShrink,
        BackColor = Color.FromArgb(31, 70, 87), ForeColor = Color.White,
        FlatStyle = FlatStyle.Flat, Margin = new Padding(8, 11, 8, 0)
    };

    private static Control Labeled(string caption, Control input)
    {
        var column = new FlowLayoutPanel
        {
            FlowDirection = FlowDirection.TopDown, WrapContents = false,
            AutoSize = true, Margin = new Padding(8, 0, 8, 0)
        };
        column.Controls.Add(new Label
        {
            Text = caption, AutoSize = true,
            Font = new Font("Segoe UI", 8.5f),
            ForeColor = TextInk
        });
        input.Margin = new Padding(1);
        input.Height = 28;
        column.Controls.Add(input);
        return column;
    }

    private static string CheckedVaultPath()
    {
        var local = Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData);
        if (string.IsNullOrWhiteSpace(local) || !Directory.Exists(local))
            throw new IOException("No private user-local application directory");
        var baseInfo = new DirectoryInfo(local);
        if (baseInfo.Attributes.HasFlag(FileAttributes.ReparsePoint))
            throw new IOException("Linked local app-data root is not allowed");
        var current = local;
        foreach (var part in new[] { "e-integrator", "Desktop", "SyntheticOrderVault-v1" })
        {
            current = Path.Combine(current, part);
            if (File.Exists(current))
                throw new IOException("Vault path component is not a directory");
            if (Directory.Exists(current) &&
                new DirectoryInfo(current).Attributes.HasFlag(FileAttributes.ReparsePoint))
                throw new IOException("Symlinked or junction vault path is not allowed");
        }
        return current;
    }

    private static void EnsureVaultParent(string vault)
    {
        var parent = Path.GetDirectoryName(vault)
            ?? throw new IOException("Missing local vault parent");
        Directory.CreateDirectory(parent);
        // Re-check just before writing: refuse junctions and symlinks.
        _ = CheckedVaultPath();
    }

    private void UpdateControls()
    {
        var active = session is not null && session.IsActive && ledger is not null;
        initialize.Enabled = !active;
        unlock.Enabled = !active;
        restore.Enabled = !active;
        lockButton.Enabled = active;
        export.Enabled = active;
        companies.Enabled = active;
        skus.Enabled = active;
        units.Enabled = active;
        priceCents.Enabled = active;
        save.Enabled = active && companies.SelectedItem is EncryptedLedgerStore.SyntheticCompany;
        prepareAccounts.Enabled = save.Enabled;
        reviewJournal.Enabled = save.Enabled;
        dispatch.Enabled = paid.Enabled = save.Enabled;
        paidReturn.Enabled = save.Enabled;
        creditSale.Enabled = save.Enabled;
        creditNote.Enabled = save.Enabled; closePeriod.Enabled = save.Enabled; advanceButton.Enabled=save.Enabled; stockButton.Enabled=save.Enabled; valuedStockButton.Enabled=save.Enabled; purchaseButton.Enabled=save.Enabled;
        trialBalance.Enabled = active && companies.SelectedItem is EncryptedLedgerStore.SyntheticCompany;
        journalHistory.Enabled = trialBalance.Enabled;
        manualTransfer.Enabled = save.Enabled;
        journalCents.Enabled = save.Enabled;
        login.Enabled = !active;
        phrase.Enabled = !active;
    }

    private void Guard(Action action, string publicError)
    {
        try
        {
            action();
        }
        catch (Exception)
        {
            // No original exception, file path, credentials, key or SQL in UI logs.
            message.Text = publicError + " Obstoječi podatki niso bili prepisani.";
        }
        finally
        {
            phrase.Clear();
            UpdateControls();
        }
    }

    private void Attach(EncryptedLedgerStore opened, EncryptedLedgerStore.Session authenticated)
    {
        session?.Revoke();
        ledger?.Dispose();
        ledger = opened;
        session = authenticated;
        idlePolicy.Start(Environment.TickCount64);
        idleTimer.Start();
        companies.Items.Clear();
        foreach (var company in opened.ListSyntheticCompanies(authenticated))
            companies.Items.Add(company);
        if (companies.Items.Count > 0) companies.SelectedIndex = 0;
        RefreshOrders();
        message.Text = "Prijava uspešna. Samo lokalna sintetična podjetja in šifrirani osnutki.";
    }

    private void CreateVault()
    {
        if (ledger is not null) throw new InvalidOperationException("Vault already open");
        var path = CheckedVaultPath();
        if (Directory.Exists(path) || File.Exists(path))
            throw new IOException("Never replace an existing local vault");
        EnsureVaultParent(path);
        var entered = phrase.Text;
        if (entered.Length < 16 || entered.Length > 1024)
            throw new ArgumentException("Local passphrase length");
        var created = EncryptedLedgerStore.CreateNew(path, login.Text, entered);
        try
        {
            var authenticated = created.Authenticate(login.Text, entered)
                ?? throw new UnauthorizedAccessException("Local synthetic login failed");
            created.CreateCompany(authenticated, "SYNTH-PODJETJE-A");
            created.CreateCompany(authenticated, "SYNTH-PODJETJE-B");
            Attach(created, authenticated);
        }
        catch
        {
            created.Dispose();
            throw;
        }
    }

    private void OpenVault()
    {
        if (ledger is not null) throw new InvalidOperationException("Vault already open");
        var path = CheckedVaultPath();
        if (!Directory.Exists(path))
            throw new IOException("No existing synthetic vault");
        var opened = EncryptedLedgerStore.OpenExisting(path);
        try
        {
            var authenticated = opened.Authenticate(login.Text, phrase.Text);
            if (authenticated is null)
                throw new UnauthorizedAccessException("Local authentication rejected");
            Attach(opened, authenticated);
        }
        catch
        {
            opened.Dispose();
            throw;
        }
    }

    private void Logout()
    {
        idleTimer.Stop();
        idlePolicy.Stop();
        session?.Revoke();
        session = null;
        ledger?.Dispose();
        ledger = null;
        if (protectedDialog is { IsDisposed: false } child) child.Close();
        companies.Items.Clear();
        orders.Items.Clear();
        phrase.Clear();
        message.Text = "Lokalna seja zaključena; demo predpregled je počiščen.";
        UpdateControls();
    }

    private (EncryptedLedgerStore Store, EncryptedLedgerStore.Session Session,
        string CompanyId) ActiveCompany()
    {
        if (session is not null && idlePolicy.IsExpired(Environment.TickCount64))
        {
            Logout();
            throw new UnauthorizedAccessException("Local session expired");
        }
        if (ledger is null || session is null || !session.IsActive ||
            companies.SelectedItem is not EncryptedLedgerStore.SyntheticCompany selected)
            throw new UnauthorizedAccessException("No valid synthetic local company session");
        return (ledger, session, selected.CompanyId);
    }

    private void RefreshOrders()
    {
        if (ledger is null || session is null) return;
        var (store, localSession, company) = ActiveCompany();
        orders.Items.Clear();
        var rows = store.ListSyntheticOrderDrafts(localSession, company);
        draftIds.Clear();
        draftIds.AddRange(rows.Select(d=>d.DraftId));
        foreach (var draft in rows)
        {
            var euros = (draft.TotalCents / 100m).ToString("N2",
                CultureInfo.GetCultureInfo("sl-SI"));
            orders.Items.Add($"{draft.CreatedUtc}    {draft.Sku,-18} " +
                $"{draft.Quantity,4} kos  {euros,14} EUR");
        }
        if (rows.Count == 0) orders.Items.Add("Ni shranjenih sintetičnih osnutkov.");
    }

    private void SaveDraft()
    {
        var (store, localSession, company) = ActiveCompany();
        if (skus.SelectedItem is not string sku || !sku.StartsWith("SYN-", StringComparison.Ordinal))
            throw new InvalidOperationException("Only synthetic SKU are allowed");
        store.SaveSyntheticOrderDraft(localSession, company,
            Guid.NewGuid().ToString("D"), sku, decimal.ToInt32(units.Value),
            decimal.ToInt64(priceCents.Value));
        RefreshOrders();
        message.Text = "Sintetični osnutek shranjen v šifrirani zbirki. Ni knjižen ali poslan.";
    }

    private void PostPaidOrder()
    {
        var (store,auth,company) = ActiveCompany();
        if (orders.SelectedIndex < 0 || orders.SelectedIndex >= draftIds.Count)
        {
            message.Text = "Najprej izberite šifriran osnutek prodaje.";
            return;
        }
        string id = draftIds[orders.SelectedIndex];
        var draft = store.ListSyntheticOrderDrafts(auth,company).Single(d=>d.DraftId==id);
        if (store.ReadCreditDraft(auth,company,id) is not null)
        {
            message.Text="Račun je že knjižen na odloženo plačilo. Uporabite pregled poravnave.";
            return;
        }
        if (store.ReadPaidDraft(auth,company,id) is { } existing)
        {
            ShowPaidReceipt(store,auth,company,existing);
            return;
        }
        using var box = new Form { Text="Lokalna plačana prodaja · sintetično", Width=510, Height=330,
            StartPosition=FormStartPosition.CenterParent, MinimizeBox=false, MaximizeBox=false, AutoScroll=true };
        var flow = new FlowLayoutPanel { Dock=DockStyle.Fill, Padding=new Padding(16), AutoScroll=true };
        box.Controls.Add(flow);
        flow.Controls.Add(new Label { Width=430,Height=55,Text=$"{draft.Sku} · {draft.Quantity} kos. Celoten prevzem in prodaja z obema plačiloma. Samo testni konti 9101–9108." });
        var cost = new NumericUpDown { Minimum=1,Maximum=10000000,Value=5000,Width=150,AccessibleName="Nabavna cena v centih" };
        var rate = new NumericUpDown { Minimum=0,Maximum=100,DecimalPlaces=2,Width=150,AccessibleName="Testna stopnja DDV v odstotkih" };
        flow.Controls.Add(Labeled("Nabava na kos (centi)",cost));
        flow.Controls.Add(Labeled("Testni DDV (%)",rate));
        var summary = new Label {Width=430,Height=55};
        var post = new Button {Text="Potrdi lokalno knjiženje",Width=245,Height=42,DialogResult=DialogResult.OK};
        var cancel = new Button {Text="Prekliči",Width=115,Height=42,DialogResult=DialogResult.Cancel};
        flow.Controls.Add(summary); flow.Controls.Add(post); flow.Controls.Add(cancel);
        box.CancelButton=cancel;
        void Preview()
        {
            try
            {
                var s=EncryptedLedgerStore.CalculatePaidSale(draft.Quantity,(long)cost.Value,draft.UnitPriceCents,(int)(rate.Value*100m));
                summary.Text=$"Izid {s.Result/100m:N2} EUR · DDV {s.TaxDue/100m:N2} EUR · denar {s.Cash/100m:N2} EUR. Debet in kredit po {s.Turnover/100m:N2} EUR.";
                post.Enabled=true;
            }
            catch (ArgumentOutOfRangeException) { summary.Text="Presežena omejitev dokumenta."; post.Enabled=false; }
        }
        cost.ValueChanged+=(_,_)=>Preview(); rate.ValueChanged+=(_,_)=>Preview();
        Preview();
        if (ShowProtectedDialog(box)!=DialogResult.OK) return;
        var live=ActiveCompany();
        if (live.CompanyId!=company || live.Session!=auth) throw new UnauthorizedAccessException();
        var journal=store.PostPaidDraft(auth,company,id,(long)cost.Value,(int)(rate.Value*100m));
        var receipt=store.ReadPaidDraft(auth,company,id);
        if (receipt is null || receipt.JournalId!=journal) throw new InvalidDataException("Missing sealed receipt");
        ShowPaidReceipt(store,auth,company,receipt);
    }


    private void ReviewDispatch()
    {
        var (store,auth,company)=ActiveCompany();
        if(orders.SelectedIndex<0||orders.SelectedIndex>=draftIds.Count)throw new InvalidOperationException("Izberi osnutek.");
        string draft=draftIds[orders.SelectedIndex];
        void Check()
        {
            var current=ActiveCompany();
            if(current.CompanyId!=company||current.Session!=auth||current.Store!=store)throw new UnauthorizedAccessException();
        }
        while(true)
        {
            Check();
            var book=store.ReadDispatch(auth,company,draft);
            var order=book.Steps.FirstOrDefault();
            var valued=store.ReadValuedStock(auth,company);
            var lots=valued.Balances.Where(v=>v.Stock.Sku==book.Sku&&v.Available>0).ToArray();
            using var box=new Form {Text="Prodaja iz zaloge · sintetični QA",Size=new Size(810,650),StartPosition=FormStartPosition.CenterParent};
            var flow=new FlowLayoutPanel {Dock=DockStyle.Fill,FlowDirection=FlowDirection.TopDown,WrapContents=false,AutoScroll=true,Padding=new Padding(12),BackColor=Surface,ForeColor=TextInk};
            box.Controls.Add(flow);
            flow.Controls.Add(new Label {Width=710,Height=60,Text=$"{book.Sku} · {book.Price} c/kos · naročeno {book.Quantity} · dobavljeno {book.Shipped} · zaračunano {book.Invoiced} · odprto {book.Outstanding/100m:N2} EUR.\r\nAvans {book.Advance/100m:N2} EUR. Izberi izvorno listino in postopek."});
            var customer=new TextBox {Width=210,MaxLength=48,Text=order?.Customer??"SYN-CUST-01",ReadOnly=order!=null};
            var rate=new ComboBox {Width=135,DropDownStyle=ComboBoxStyle.DropDownList,Enabled=order==null};
            int[] rates=[0,950,2200];rate.Items.AddRange(["0 %","9,5 %","22 %"]);rate.SelectedIndex=Array.IndexOf(rates,order?.Rate??2200);
            var header=new FlowLayoutPanel {AutoSize=true};
            header.Controls.AddRange([Labeled("Kupec QA",customer),Labeled("DDV QA",rate)]);
            var history=new ListBox {Width=725,Height=125,HorizontalScrollbar=true,AccessibleName="Listine kupca in odprte količine oziroma centi"};
            foreach(var e in book.Steps)
            {
                var source=book.Steps.FirstOrDefault(x=>x.Id==e.Parent)?.Document??"osnutek";
                string open=e.Kind is "invoice" or "advance"?$"odprto {book.Remaining(e)/100m:N2} EUR":e.Kind=="bank"?"usklajeno":e.Kind=="pay"?"":$"preostanek {book.Remaining(e)} kos";
                history.Items.Add($"{source} → {e.Document} · {e.Units} kos · {e.Amount/100m:N2} EUR · {open} · {e.Issue?.Lot} {e.Issue?.Serial}");
            }
            var lotsList=new ComboBox {Width=650,DropDownStyle=ComboBoxStyle.DropDownList,AccessibleName="Prosti LOT in serija"};
            foreach(var v in lots)lotsList.Items.Add($"{v.Stock.Warehouse} · {v.Stock.Lot} · {v.Stock.Serial} · prosto {v.Available} kos");
            if(lots.Length>0)lotsList.SelectedIndex=0;
            var count=new NumericUpDown {Width=170,Minimum=1,Maximum=200,Value=1};
            var cents=new NumericUpDown {Width=170,Minimum=1,Maximum=4000000000m,Value=1};
            var entry=new FlowLayoutPanel {AutoSize=true};
            var operation=new ComboBox {Width=265,DropDownStyle=ComboBoxStyle.DropDownList};
            operation.Items.AddRange(["Osnovni korak","Prejmi avans","Porabi avans (FIFO)","Vrni avans","Dobropis","Storno računa","Vrni preplačilo","Prevzemi vrnjeno blago","Uskladi priliv","Uskladi odliv"]);
            var bankLine=new NumericUpDown {Width=165,Minimum=1,Maximum=999999999999m,Value=1};
            var bankField=Labeled("ID vrstice izpiska QA",bankLine);
            bankField.Visible=false;
            header.Controls.Add(bankField);
            operation.SelectedIndex=0;
            entry.Controls.AddRange([Labeled("Postopek",operation),Labeled("Količina",count),Labeled("Znesek v centih",cents)]);
            var summary=new Label {Width=715,Height=62};
            var apply=ActionButton("Potrdi naročilo");apply.DialogResult=DialogResult.OK;
            var cancel=ActionButton("Nazaj");cancel.DialogResult=DialogResult.Cancel;box.CancelButton=cancel;
            var actions=new FlowLayoutPanel {AutoSize=true};actions.Controls.AddRange([apply,cancel]);
            flow.Controls.AddRange([header,history,lotsList,entry,summary,actions]);
            EncryptedLedgerStore.SaleStep? selected=null;
            string kind="";
            long amount=0;
            void UpdateSale()
            {
                selected=history.SelectedIndex<0?null:book.Steps[history.SelectedIndex];
                kind=selected?.Kind switch {null=>"order","order"=>"ship","ship"=>"invoice","invoice"=>"pay",_=>""};
                long available=selected==null?book.Quantity:book.Remaining(selected);
                bankField.Visible=operation.SelectedIndex is 8 or 9;
                if(operation.SelectedIndex>0)
                {
                    kind=operation.SelectedIndex switch {1=>"advance",2=>"apply",3=>"release",4=>"credit",5=>"void",6=>"refund",7=>"return",_=>"bank"};
                    count.Enabled=kind is "credit" or "return";
                    cents.Enabled=kind is "advance" or "apply" or "release" or "refund" or "bank";
                    lotsList.Enabled=false;
                    int units=(int)count.Value;
                    amount=(long)cents.Value;
                    bool invoice=selected?.Kind=="invoice";
                    bool valid=kind switch {
                        "bank"=>selected!=null&&book.CanMatch(selected,amount,operation.SelectedIndex==8),
                        "advance"=>selected?.Kind=="order"&&book.AcceptsDeposit(amount,selected.Rate),
                        "apply"=>invoice&&amount<=available&&amount<=book.Advance,
                        "release"=>selected?.Kind=="advance"&&amount<=available,
                        "refund"=>invoice&&amount<=-available,
                        "credit"=>invoice&&units<=book.Creditable(selected!),
                        "void"=>invoice&&!book.Steps.Any(x=>x.Parent==selected!.Id),
                        "return"=>selected?.Kind=="credit"&&units<=available,
                        _=>false};
                    if(valid)amount=kind switch {
                        "credit"=>book.CreditAmount(selected!,units),"void"=>selected!.Amount,
                        "return"=>checked(units*valued.Moves.Single(x=>x.Move==book.Origin(selected!)).UnitCents),_=>amount};
                    apply.Enabled=valid;
                    apply.Text="Potrdi · "+operation.Text;
                    if(kind=="bank")
                    {
                        summary.Text=valid?$"{selected!.Document} · {amount/100m:N2} EUR. Povezava z izpiskom QA brez ponovnega knjiženja.":
                            "Izberi še neusklajeno plačilo ali avans za priliv, vračilo za odliv. Vpiši točen znesek in enolični ID vrstice izpiska.";
                        return;
                    }
                    summary.Text=valid?$"{selected!.Document} · {operation.Text} · {amount/100m:N2} EUR. Samo lokalna evidenca. Dobropis ne spremeni zaloge.":
                        "Preveri izvor, razpoložljivi znesek in količino. Vračilo blaga zahteva dobropis za izvirni LOT in serijo.";
                    return;
                }
                var take=(int)count.Value;
                var net=take*book.Price;var tax=checked((net*rates[rate.SelectedIndex]+5000)/10000);
                amount=kind=="invoice"?net+tax:kind=="pay"?(long)cents.Value:0;
                count.Enabled=kind is "ship" or "invoice";cents.Enabled=kind=="pay";lotsList.Enabled=kind=="ship";
                apply.Text=kind switch {"order"=>"Potrdi naročilo","ship"=>"Izdaj dobavnico","invoice"=>"Knjiži račun","pay"=>"Knjiži plačilo",_=>"Plačilo knjiženo"};
                apply.Enabled=kind switch {
                    "order"=>order==null&&lots.Length>0,
                    "ship"=>take<=available&&lotsList.SelectedIndex>=0&&lots[lotsList.SelectedIndex].Available>=take,
                    "invoice"=>take<=available,"pay"=>amount<=available,_=>false};
                summary.Text=kind switch {
                    "order"=>lots.Length==0?"Najprej zagotovi prosto vrednostno zalogo istega artikla.":"Potrditev trajno izbere dobave iz zaloge. Takojšnja prodaja, avansi in stari račun za ta osnutek ne bodo več na voljo.",
                    "ship"=>$"Odprto za dobavo {available} kos. Izdaja zmanjša vrednostno zalogo.",
                    "invoice"=>$"Na dobavnici še {available} kos. Neto {net} c, DDV {tax} c, skupaj {amount} c.",
                    "pay"=>$"Odprto na računu {available} c. Brez bančnih transakcij.",_=>"Izberi izvorno listino."};
            }
            operation.SelectedIndexChanged+=(_,_)=>UpdateSale();
            history.SelectedIndexChanged+=(_,_)=>UpdateSale();lotsList.SelectedIndexChanged+=(_,_)=>UpdateSale();
            count.ValueChanged+=(_,_)=>UpdateSale();cents.ValueChanged+=(_,_)=>UpdateSale();
            if(order!=null)history.SelectedIndex=0;
            UpdateSale();
            if(ShowProtectedDialog(box)!=DialogResult.OK)return;
            Check();
            var key=Guid.NewGuid();
            var prefix=kind switch {"bank"=>"SYN-BANK-","order"=>"SYN-SO-","ship"=>"SYN-DOC-","invoice"=>"SYN-INV-","pay"=>"SYN-PAY-",
                "credit"=>"SYN-CN-","void"=>"SYN-VOID-","refund"=>"SYN-REF-","return"=>"SYN-DOC-",
                "advance"=>"SYN-ADV-","apply"=>"SYN-USE-","release"=>"SYN-REL-",_=>throw new InvalidOperationException()};
            var number=prefix+(kind=="bank"?((long)bankLine.Value).ToString("D12",System.Globalization.CultureInfo.InvariantCulture):key.ToString("N").ToUpperInvariant());
            int qty=kind switch {"order"=>book.Quantity,"void"=>selected!.Units,
                "ship" or "invoice" or "credit" or "return"=>(int)count.Value,_=>0};
            EncryptedLedgerStore.StockMove? issue=null;
            if(kind=="ship")
            {
                var s=lots[lotsList.SelectedIndex].Stock;
                issue=new(key.ToString("D"),s.Sku,s.Lot,s.Serial,s.Warehouse,"-",qty,number);
            }
            if(kind=="return")issue=book.Receipt(selected!,key.ToString("D"),number,qty);
            store.RecordDispatch(auth,company,new(key.ToString("D"),draft,kind,number,selected?.Id??draft,
                customer.Text.Trim(),rates[rate.SelectedIndex],qty,amount,issue),book.Steps.Length);
        }
    }

    private void ReviewCreditOrder()
    {
        var (store,auth,company)=ActiveCompany();
        if(orders.SelectedIndex<0 || orders.SelectedIndex>=draftIds.Count)
            throw new InvalidOperationException("Select order");
        var id=draftIds[orders.SelectedIndex];
        var draft=store.ListSyntheticOrderDrafts(auth,company).Single(d=>d.DraftId==id);
        var invoice=store.ReadCreditDraft(auth,company,id);
        var advance=store.ReadAdvance(auth,company,id);
        void CheckContext()
        {
            var live=ActiveCompany();
            if(live.CompanyId!=company || live.Session!=auth || live.Store!=store)
                throw new UnauthorizedAccessException("Local context changed");
        }
        if(invoice is null)
        {
            if(store.ReadPaidDraft(auth,company,id) is not null)
            {
                message.Text="Račun je že knjižen kot plačana prodaja.";
                return;
            }
            using var confirm=new Form { Text="Lokalni račun na odloženo plačilo · QA",Width=585,Height=335,
                StartPosition=FormStartPosition.CenterParent,MinimizeBox=false,MaximizeBox=false };
            var flow=new FlowLayoutPanel { Dock=DockStyle.Fill,Padding=new Padding(16),AutoScroll=true };
            confirm.Controls.Add(flow);
            flow.Controls.Add(new Label { Width=505,Height=64,Text=$"{draft.Sku} · {draft.Quantity} kos. Nabava in plačilo dobavitelju; prodaja kupcu ustvari terjatev. Samo sintetična evidenca." });
            var cost=new NumericUpDown { Minimum=1,Maximum=10000000,Value=5000,Width=150,AccessibleName="Nabavna cena (centi)" };
            var rate=new NumericUpDown { Minimum=0,Maximum=100,Value=advance is null?22:advance.RateBps/100m,DecimalPlaces=2,Width=150,AccessibleName="Testna stopnja DDV",Enabled=advance is null };
            flow.Controls.Add(Labeled("Nabavna cena (centi)",cost)); flow.Controls.Add(Labeled("Testni DDV (%)",rate));
            var summary=new Label { Width=505,Height=55 };
            var submit=new Button { Text="Potrdi račun QA",Width=180,Height=42,DialogResult=DialogResult.OK };
            var cancel=new Button { Text="Prekliči",Width=110,Height=42,DialogResult=DialogResult.Cancel };
            flow.Controls.Add(summary); flow.Controls.Add(submit); flow.Controls.Add(cancel);
            confirm.CancelButton=cancel;
            void Preview()
            {
                try
                {
                    var sale=EncryptedLedgerStore.CalculatePaidSale(draft.Quantity,(long)cost.Value,draft.UnitPriceCents,(int)(rate.Value*100m));
                    summary.Text=$"Terjatev {(sale.Revenue+sale.OutputTax)/100m:N2} EUR · plačilo dobavitelju {(sale.Cost+sale.InputTax)/100m:N2} EUR.";
                    submit.Enabled=true;
                }
                catch(ArgumentOutOfRangeException) { summary.Text="Presežena omejitev dokumenta."; submit.Enabled=false; }
            }
            cost.ValueChanged+=(_,_)=>Preview();rate.ValueChanged+=(_,_)=>Preview();Preview();
            if(ShowProtectedDialog(confirm)!=DialogResult.OK) return;
            CheckContext();
            store.PostCreditDraft(auth,company,id,(long)cost.Value,(int)(rate.Value*100m));
            invoice=store.ReadCreditDraft(auth,company,id) ?? throw new InvalidDataException("Missing invoice");
        }
        using var box=new Form {Text="Terjatev in prejeta plačila · QA",Width=610,Height=415,
            StartPosition=FormStartPosition.CenterParent,MinimizeBox=false,MaximizeBox=false};
        var panel=new FlowLayoutPanel { Dock=DockStyle.Fill,Padding=new Padding(16),AutoScroll=true };
        box.Controls.Add(panel);
        panel.Controls.Add(new Label { Width=530,Height=65,Text=$"Račun {invoice.Gross/100m:N2} EUR · dobropisi {invoice.Credited/100m:N2} EUR · poravnan avans {invoice.AppliedAdvance/100m:N2} EUR · prejeto {invoice.Paid/100m:N2} EUR · odprto {invoice.Outstanding/100m:N2} EUR. Brez bančnih transakcij." });
        var history=new ListBox { Width=525,Height=145,AccessibleName="Zgodovina sintetičnih poravnav" };
        foreach(var payment in invoice.Payments) history.Items.Add($"{payment.Cents/100m:N2} EUR · {payment.Reference}");
        foreach(var note in invoice.Credits) history.Items.Add($"Dobropis {note.Units} kos · {note.Gross/100m:N2} EUR · {note.Reference}");
        if(invoice.Payments.Count==0 && invoice.Credits.Count==0) history.Items.Add("Ni knjiženih plačil ali dobropisov.");
        panel.Controls.Add(history);
        var cents=new NumericUpDown { Minimum=0,Maximum=invoice.Outstanding,Value=invoice.Outstanding,Width=150,AccessibleName="Znesek poravnave v centih" };
        panel.Controls.Add(Labeled("Prejeto plačilo (centi)",cents));
        var pay=new Button { Text="Potrdi lokalno poravnavo",Width=220,Height=42,DialogResult=DialogResult.OK,Enabled=invoice.Outstanding>0 && invoice.Advance is not {AppliedJournalId:null} };
        cents.ValueChanged+=(_,_)=>pay.Enabled=cents.Value>0 && invoice.Advance is not {AppliedJournalId:null};
        var close=new Button { Text="Zapri",Width=110,Height=42,DialogResult=DialogResult.Cancel };
        panel.Controls.Add(pay);panel.Controls.Add(close);box.CancelButton=close;
        if(ShowProtectedDialog(box)!=DialogResult.OK) return;
        CheckContext();
        store.PostCreditPayment(auth,company,id,Guid.NewGuid().ToString("D"),(long)cents.Value);
        var updated=store.ReadCreditDraft(auth,company,id) ?? throw new InvalidDataException("Missing receipt");
        message.Text=$"Poravnava QA knjižena. Prejeto {updated.Paid/100m:N2} EUR · odprto {updated.Outstanding/100m:N2} EUR.";
    }




    private void ReviewOperations(bool production)
    {
        var (store,auth,company)=ActiveCompany();
        string Id()=>Guid.NewGuid().ToString("D");
        string Token(string prefix)=>prefix+Guid.NewGuid().ToString("N")[..12].ToUpperInvariant();
        void Check()
        {
            var current=ActiveCompany();
            if(current.CompanyId!=company||current.Session!=auth||current.Store!=store)throw new UnauthorizedAccessException();
        }
        if(production)
        {
            var pending=store.ReadProduction(auth,company).Where(x=>!x.Closed).ToArray();
            if(pending.Length>0)
            {
                using var pick=new Form {Text="Odprti nalogi QA",Size=new Size(740,420),StartPosition=FormStartPosition.CenterParent};
                var list=new ListBox {Dock=DockStyle.Fill,HorizontalScrollbar=true,AccessibleName="Shranjeni načrti"};
                foreach(var row in pending)list.Items.Add($"{row.Plan.Job.Document} · {row.Plan.Job.Product.Sku} · prevzeto {row.Finished}/{row.Plan.Job.Product.Quantity} · v delu {row.Wip} c");
                var start=ActionButton("Nov načrt");start.Dock=DockStyle.Bottom;start.DialogResult=DialogResult.Yes;
                var finish=ActionButton("Preglej izbrani nalog");finish.Dock=DockStyle.Bottom;finish.DialogResult=DialogResult.OK;
                pick.Controls.AddRange([list,start,finish]);
                var choice=ShowProtectedDialog(pick);Check();
                if(choice==DialogResult.OK&&list.SelectedIndex>=0)
                {
                    var state=pending[list.SelectedIndex];var plan=state.Plan;var job=plan.Job;
                    var summary=string.Join(Environment.NewLine,job.Materials.Select(m=>$"{m.Sku} · {m.From} · {m.Lot} · {m.Serial} × {m.Quantity}"));
                    using var confirm=new Form {Text="Faze proizvodnje QA",Size=new Size(685,585),StartPosition=FormStartPosition.CenterParent};
                    var post=ActionButton("Zaključi vse in knjiži");post.DialogResult=DialogResult.OK;post.Dock=DockStyle.Bottom;
                    confirm.Controls.Add(new TextBox {Multiline=true,ReadOnly=true,Dock=DockStyle.Fill,ScrollBars=ScrollBars.Vertical,
                        Text=$"{job.Document} · {job.Product.Sku} × {job.Product.Quantity} · {job.Cost/job.Product.Quantity} c/kos\r\n{summary}\r\nNačrt {job.Cost} c. Material {job.Cost-plan.Labor-plan.Overhead}, delo {plan.Labor}, režija {plan.Overhead}.\r\nKnjiženo v centih: material {state.Material}, delo {state.Labor}, režija {state.Overhead}, prevzem {state.ReleasedCost}, nedokončano {state.Wip}.\r\n"+
                        (state.Reserved?"Vnesite nova skupna števila kosov od začetka naloga. Poraba se zaokroži navzgor. Prevzem je lahko poznejši.":"Starejši načrt brez rezervacije. Ob zaključku se preveri prosta zaloga.")});
                    var cancelPlan=ActionButton(state.Started>0?"Ustavi in sprosti preostanek":"Prekliči načrt");cancelPlan.DialogResult=DialogResult.Abort;cancelPlan.Dock=DockStyle.Bottom;
                    var startTo=new NumericUpDown {Minimum=state.Started,Maximum=job.Product.Quantity,Value=state.Started,AccessibleName="Začeto skupaj"};
                    var finishTo=new NumericUpDown {Minimum=state.Finished,Maximum=job.Product.Quantity,Value=state.Finished,AccessibleName="Prevzeto skupaj"};
                    if(state.Reserved)
                    {
                        var controls=new FlowLayoutPanel {Dock=DockStyle.Bottom,Height=100,AutoScroll=true};
                        var stage=ActionButton("Knjiži fazo");stage.DialogResult=DialogResult.Retry;stage.Enabled=false;
                        void Change()=>stage.Enabled=finishTo.Value<=startTo.Value&&(startTo.Value>state.Started||finishTo.Value>state.Finished);
                        startTo.ValueChanged+=(_,_)=>Change();finishTo.ValueChanged+=(_,_)=>Change();
                        controls.Controls.AddRange([Labeled("Začeto skupaj",startTo),Labeled("Prevzeto skupaj",finishTo),stage]);
                        confirm.Controls.Add(controls);
                    }
                    confirm.Controls.Add(post);confirm.Controls.Add(cancelPlan);
                    var decision=ShowProtectedDialog(confirm);Check();
                    if(decision==DialogResult.Retry)store.StageWork(auth,company,job.Id,Id(),(int)startTo.Value,(int)finishTo.Value);
                    else if(decision==DialogResult.OK)
                    {
                        if(state.Started==0)store.CompleteWork(auth,company,job);
                        else store.StageWork(auth,company,job.Id,Id(),job.Product.Quantity,job.Product.Quantity);
                    }
                    else if(decision==DialogResult.Abort)
                    {
                        var warning=state.Started==0?"Trajno prekličem načrt in sprostim zalogo?":$"Ustavim nalog, odpišem {state.Wip} c nedokončane proizvodnje na 9201 in sprostim rezervacijo? Prevzemi ostanejo knjiženi.";
                        if(MessageBox.Show(warning,"Ustavitev QA",MessageBoxButtons.YesNo,MessageBoxIcon.Warning,MessageBoxDefaultButton.Button2)==DialogResult.Yes)
                        {
                            Check();
                            if(state.Started==0)store.CancelWork(auth,company,job.Id);
                            else store.StageWork(auth,company,job.Id,Id(),state.Started,state.Finished,true);
                        }
                    }
                    return;
                }
                if(choice!=DialogResult.Yes)return;
            }
        }
        var receipts=store.ReadPurchases(auth,company).Where(x=>x.Receipt!=null&&x.Invoice==null).ToArray();
        var stock=store.ReadValuedStock(auth,company).Balances.ToArray();
        using var form=new Form {Text=production?"Načrt in zaključek proizvodnje QA":"Združeni račun dobavitelja QA",
            Size=new Size(850,640),StartPosition=FormStartPosition.CenterParent};
        var flow=new FlowLayoutPanel {Dock=DockStyle.Fill,FlowDirection=FlowDirection.TopDown,WrapContents=false,AutoScroll=true,Padding=new Padding(12),BackColor=Surface,ForeColor=TextInk};
        form.Controls.Add(flow);
        var level=new ComboBox {DropDownStyle=ComboBoxStyle.DropDownList,AccessibleName="Podrobnosti",Width=180};
        level.Items.AddRange(["Osnovno","Običajno","Napredno"]);level.SelectedIndex=0;
        flow.Controls.Add(level);
        var grid=new DataGridView {Width=770,Height=245,AllowUserToAddRows=false,AllowUserToDeleteRows=false,
            AllowUserToOrderColumns=true,RowHeadersVisible=false,AutoSizeColumnsMode=DataGridViewAutoSizeColumnsMode.Fill,
            ForeColor=Color.Black,AccessibleName=production?"Kosovnica in količine porabe":"Prevzemi za skupni račun"};
        if(production)grid.Columns.Add("qty","Poraba (kos)");
        else grid.Columns.Add(new DataGridViewCheckBoxColumn {HeaderText="Vključi"});
        grid.Columns.Add("item",production?"Artikel":"Dobavitelj in prevzem");
        grid.Columns.Add("qtyAvailable",production?"Prosto / rez.":"Količina");grid.Columns.Add("cost","Cena v centih");
        grid.Columns.Add("lot","LOT");grid.Columns.Add("context",production?"Skladišče / serija":"Testni DDV");
        foreach(DataGridViewColumn column in grid.Columns){column.SortMode=DataGridViewColumnSortMode.NotSortable;column.ReadOnly=column.Index!=0;}
        if(production)foreach(var x in stock)grid.Rows.Add("0",x.Stock.Sku,$"{x.Available} / {x.Reserved}",x.UnitCents,x.Stock.Lot,x.Stock.Warehouse+" / "+x.Stock.Serial);
        else foreach(var v in receipts)grid.Rows.Add(false,v.Order.Supplier+" "+v.Order.Receipt.Document,v.Order.Receipt.Quantity,v.Order.UnitCents,v.Order.Receipt.Lot,v.Order.RateBps/100m+" %");
        flow.Controls.Add(grid);
        var doc=new TextBox {Width=235,MaxLength=48,Text=Token(production?"SYN-WO-":"SYN-INV-")};
        flow.Controls.Add(Labeled(production?"Številka naloga":"Številka računa",doc));
        var product=new TextBox {Width=200,MaxLength=48,Text="SYN-PRINT-0001"};
        var units=new NumericUpDown {Minimum=1,Maximum=1000000,Value=1};
        var net=new NumericUpDown {Maximum=1000000000000000m,Width=200};
        var tax=new NumericUpDown {Maximum=1000000000000000m,Width=200};
        if(production)
        {
            net.Maximum=tax.Maximum=1000000000;
            flow.Controls.AddRange([Labeled("Končni izdelek",product),Labeled("Načrtovana količina",units),
                Labeled("Delo (centi)",net),Labeled("Režija (centi)",tax)]);
        }
        else flow.Controls.AddRange([Labeled("Neto po računu (centi)",net),Labeled("DDV po računu (centi)",tax)]);
        var totals=new Label {Width=760,Height=56};flow.Controls.Add(totals);
        var ok=ActionButton(production?"Shrani in rezerviraj":"Potrdi knjiženje QA");ok.DialogResult=DialogResult.OK;
        var cancel=ActionButton("Prekliči");cancel.DialogResult=DialogResult.Cancel;form.CancelButton=cancel;
        flow.Controls.AddRange([ok,cancel]);
        var quantities=new int[grid.Rows.Count];
        void UpdateTotals()
        {
            grid.Columns[4].Visible=production||level.SelectedIndex>0;
            grid.Columns[5].Visible=production||level.SelectedIndex==2;
            ok.Enabled=false;
            long total=0;
            for(int i=0;i<quantities.Length;i++)
            {
                var cell=grid.Rows[i].Cells[0].Value;
                if(production)
                {
                    if(!int.TryParse(cell?.ToString(),out var q)||q<0||q>1000000||q>stock[i].Available)
                    {totals.Text="Preverite količine porabe.";return;}
                    quantities[i]=q;total+=q*stock[i].UnitCents;
                }
                else
                {
                    quantities[i]=cell is true?1:0;
                    if(quantities[i]>0)total+=receipts[i].Order.Receipt.Quantity*receipts[i].Order.UnitCents;
                }
            }
            var chosen=Enumerable.Range(0,quantities.Length).Where(i=>quantities[i]>0).ToArray();
            if(production)
            {
                total+=(long)(net.Value+tax.Value);
                totals.Text=$"Skupaj {total} centov. Prevzem v SYN-WH-A. Cena na kos mora biti v celih centih.";
                ok.Enabled=chosen.Length is >0 and <=16&&total%(int)units.Value==0&&total/(int)units.Value<=10000000;
            }
            else
            {
                long vat=chosen.Select(i=>receipts[i].Order).GroupBy(x=>x.RateBps)
                    .Sum(g=>(long)(((Int128)g.Sum(x=>x.UnitCents*x.Receipt.Quantity)*g.Key+5000)/10000));
                totals.Text=$"Izberite 2–100 prevzemov istega dobavitelja. Neto {total}, DDV {vat}, skupaj {total+vat} centov.";
                ok.Enabled=chosen.Length is >=2 and <=100&&chosen.Select(i=>receipts[i].Order.Supplier).Distinct().Count()==1&&net.Value==total&&tax.Value==vat;
            }
        }
        grid.CurrentCellDirtyStateChanged+=(_,_)=>{if(!production&&grid.IsCurrentCellDirty)grid.CommitEdit(DataGridViewDataErrorContexts.Commit);};
        grid.CellValueChanged+=(_,_)=>UpdateTotals();level.SelectedIndexChanged+=(_,_)=>UpdateTotals();
        foreach(var n in new[]{net,tax,units})n.ValueChanged+=(_,_)=>UpdateTotals();
        form.Resize+=(_,_)=>grid.Width=Math.Max(360,form.ClientSize.Width-56);
        UpdateTotals();
        if(ShowProtectedDialog(form)!=DialogResult.OK)return;
        Check();grid.EndEdit();UpdateTotals();if(!ok.Enabled)return;
        var indices=Enumerable.Range(0,quantities.Length).Where(i=>quantities[i]>0).ToArray();
        if(!production)store.InvoiceReceipts(auth,company,Id(),doc.Text.Trim(),indices.Select(i=>receipts[i].Order.Id),(long)net.Value,(long)tax.Value);
        else
        {
            var materials=indices.Select(i=>{
                var s=stock[i].Stock;
                return new EncryptedLedgerStore.StockMove(Id(),s.Sku,s.Lot,s.Serial,s.Warehouse,"-",quantities[i],Token("SYN-DOC-"));
            }).ToArray();
            store.PlanWork(auth,company,new(Id(),doc.Text.Trim(),materials,
                new(Id(),product.Text.Trim(),Token("SYN-LOT-"),"-","-","SYN-WH-A",(int)units.Value,Token("SYN-DOC-")),
                indices.Sum(i=>stock[i].UnitCents*quantities[i])+(long)(net.Value+tax.Value),"-"),(long)net.Value,(long)tax.Value);
        }
    }

    private void ReviewPurchases()
    {
        var (store,auth,company)=ActiveCompany();
        void RequireSame()
        {
            var current=ActiveCompany();
            if(current.CompanyId!=company||current.Session!=auth||current.Store!=store)throw new UnauthorizedAccessException();
        }
        string Id()=>Guid.NewGuid().ToString("D");
        string Token(string prefix)=>prefix+Guid.NewGuid().ToString("N")[..12].ToUpperInvariant();
        string Money(long cents)=>(cents/100m).ToString("N2",CultureInfo.GetCultureInfo("sl-SI"))+" EUR";
        while(true)
        {
            RequireSame();
            var rows=store.ReadPurchases(auth,company).Reverse().ToArray();
            using var box=new Form {Text="Nabava in obveznosti · sintetični QA",Size=new Size(880,620),
                MinimumSize=new Size(620,450),StartPosition=FormStartPosition.CenterParent};
            var flow=new FlowLayoutPanel {Dock=DockStyle.Fill,FlowDirection=FlowDirection.TopDown,WrapContents=false,
                AutoScroll=true,Padding=new Padding(14),BackColor=Surface,ForeColor=TextInk};
            box.Controls.Add(flow);
            flow.Controls.Add(new Label {AutoSize=true,Text="Samo lokalni sintetični podatki. Plačila, dobropisi in povračila se vodijo po prevzemu."});
            var mode=new ComboBox {Width=150,DropDownStyle=ComboBoxStyle.DropDownList,AccessibleName="Raven podrobnosti"};
            mode.Items.AddRange(["Osnovno","Običajno","Napredno"]);mode.SelectedIndex=0;
            flow.Controls.Add(Labeled("Podrobnosti",mode));
            var list=new ListBox {Width=800,Height=165,AccessibleName="Nabavna naročila in odprte obveznosti"};
            flow.Controls.Add(list);
            var details=new TextBox {Width=800,Height=123,Multiline=true,ReadOnly=true,ScrollBars=ScrollBars.Vertical,
                AccessibleName="Podrobnosti in zneski izbranega naročila"};
            flow.Controls.Add(details);
            var actions=new FlowLayoutPanel {AutoSize=true,WrapContents=true,MaximumSize=new Size(800,0)};
            var create=ActionButton("Novo naročilo");var next=ActionButton("Naslednji korak");
            var document=ActionButton("Šifrirani arhiv");var exit=ActionButton("Zapri");
            var groups=ActionButton("Večpostavkovna naročila");
            groups.Click+=(_,_)=>Choose("groups");
            var combined=ActionButton("Združeni račun");var work=ActionButton("Proizvodni nalog");
            var credit=ActionButton("Vrni blago");var refundButton=ActionButton("Prejeto povračilo");
            combined.Click+=(_,_)=>Choose("combined");work.Click+=(_,_)=>Choose("work");
            credit.Click+=(_,_)=>Choose("return");refundButton.Click+=(_,_)=>Choose("refund");
            var report=ActionButton("Stanje in uskladitev");report.Click+=(_,_)=>Choose("report");
            actions.Controls.AddRange([create,groups,next,combined,credit,refundButton,work,document,report,exit]);flow.Controls.Add(actions);
            string action="";
            void Choose(string command){action=command;box.DialogResult=DialogResult.OK;}
            create.Click+=(_,_)=>Choose("create");next.Click+=(_,_)=>Choose("next");document.Click+=(_,_)=>Choose("document");
            exit.Click+=(_,_)=>{box.DialogResult=DialogResult.Cancel;};box.CancelButton=exit;
            foreach(var v in rows)
                list.Items.Add($"{v.Order.Document} · {v.Order.Supplier} · "+(v.Receipt is null?"Naročeno":v.Invoice is null?"Prevzeto":v.RefundDue>0?"Povračilo "+Money(v.RefundDue):v.Outstanding==0?"Zaprto":"Odprta obveznost "+Money(v.Outstanding)));
            void Refresh()
            {
                bool selected=list.SelectedIndex>=0;
                next.Enabled=selected;document.Enabled=selected;credit.Enabled=refundButton.Enabled=false;
                if(!selected){details.Text="Izberite ali ustvarite sintetično naročilo.";return;}
                var v=rows[list.SelectedIndex];next.Text=v.Receipt is null?"Potrdi prevzem":v.Invoice is null?"Vnesi račun":"Evidentiraj plačilo";
                next.Enabled=v.Invoice is null||v.Outstanding>0;
                credit.Enabled=v.Invoice!=null&&v.Returned<v.Order.Receipt.Quantity;
                refundButton.Enabled=v.RefundDue>0;
                details.Text=$"{v.Order.Receipt.Sku} · {v.Order.Receipt.Quantity} kos · neto {Money(checked(v.Order.UnitCents*v.Order.Receipt.Quantity))}\r\n"+
                    (v.Invoice is null?"Račun še ni evidentiran.":$"DDV {Money(v.Invoice.Tax)} · skupaj {Money(v.Invoice.Gross)} · odprto {Money(v.Outstanding)}");
                if(v.Invoice is {} inv)details.AppendText($"\r\n{inv.Document} · vrnjeno {v.Returned} · za povračilo {Money(v.RefundDue)}");
                if(v.Batch is {} batch)details.AppendText($"\r\nZdruženi račun {Money(batch.Net+batch.Tax)} · prikazan je delež prevzema.");
                if(mode.SelectedIndex>=1)details.AppendText($"\r\nLOT {v.Order.Receipt.Lot} · skladišče {v.Order.Receipt.To} · testni DDV {v.Order.RateBps/100m:N2}%");
                if(mode.SelectedIndex==2)details.AppendText($"\r\nTemeljnice: {v.Receipt?.Journal ?? "-"}; {v.Invoice?.Journal ?? "-"}; plačila {v.Payments.Count}.");
            }
            list.SelectedIndexChanged+=(_,_)=>Refresh();mode.SelectedIndexChanged+=(_,_)=>Refresh();
            if(rows.Length>0)list.SelectedIndex=0;Refresh();
            if(ShowProtectedDialog(box)!=DialogResult.OK)return;
            RequireSame();
            if(action is "combined" or "work"){ReviewOperations(action=="work");continue;}
            if(action=="report")
            {
                var progress=store.ReadProduction(auth,company);
                var inventory=store.ReadValuedStock(auth,company).Balances;
                var trial=store.ReadTrialBalance(auth,company);
                long Gl(string code)=>trial.Accounts.Where(x=>x.Account==code).Sum(x=>x.NetCents);
                var values=new List<string>{"Sintetično stanje podjetja · lokalne knjižbe",
                    $"Vrednost zalog {Money(inventory.Sum(v=>v.ValueCents))} · GL 9191 {Money(Gl("9191"))}",
                    $"Rezervirano {Money(inventory.Sum(v=>checked(v.Reserved*v.UnitCents)))}",
                    $"Nedokončana proizvodnja {Money(progress.Sum(v=>v.Wip))} · GL 9200 {Money(Gl("9200"))}",
                    $"Odpis {Money(progress.Sum(v=>v.Variance))} · GL 9201 {Money(Gl("9201"))}",
                    $"Odprte obveznosti {Money(rows.Sum(v=>v.Outstanding))} · GL 9195 {Money(-Gl("9195"))}",
                    $"Odprta povračila {Money(rows.Sum(v=>v.RefundDue))} · GL 9197 {Money(Gl("9197"))}",
                    $"Debet {Money(trial.DebitCents)} · kredit {Money(trial.CreditCents)}", "", "Dobavitelji"};
                foreach(var supplierRows in rows.GroupBy(x=>x.Order.Supplier))
                    values.Add($"{supplierRows.Key} · obveznosti {Money(supplierRows.Sum(v=>v.Outstanding))} · povračila {Money(supplierRows.Sum(v=>v.RefundDue))}");
                values.Add("");values.Add("Proizvodni načrti in faze");
                foreach(var j in progress)
                    values.Add($"{j.Plan.Job.Document} · {(j.Closed?"zaprto":"odprto")} · začeto {j.Started} · prevzeto {j.Finished}/{j.Plan.Job.Product.Quantity} · material {Money(j.Material)} · delo {Money(j.Labor)} · režija {Money(j.Overhead)} · v delu {Money(j.Wip)} · odpis {Money(j.Variance)}");
                using var overview=new Form {Text="Uskladitev QA",Size=new Size(850,580),StartPosition=FormStartPosition.CenterParent};
                overview.Controls.Add(new TextBox {Multiline=true,ReadOnly=true,Dock=DockStyle.Fill,ScrollBars=ScrollBars.Vertical,Lines=values.ToArray(),AccessibleName="Stanje in primerjava s konti"});
                RequireSame();ShowProtectedDialog(overview);continue;
            }
            if(action=="groups"){ReviewPurchaseGroups();continue;}
            if(action=="create")
            {
                using var input=new Form {Text="Novo sintetično nabavno naročilo",Size=new Size(650,440),StartPosition=FormStartPosition.CenterParent};
                var fields=new FlowLayoutPanel {Dock=DockStyle.Fill,AutoScroll=true,Padding=new Padding(16),BackColor=Surface};
                input.Controls.Add(fields);
                var supplier=new TextBox {Text="SYN-SUP-01",Width=180,MaxLength=48,AccessibleName="Testni dobavitelj"};
                var sku=new TextBox {Text="SYN-ART-02",Width=180,MaxLength=48,AccessibleName="Artikel"};
                var lot=new TextBox {Text=Token("SYN-LOT-"),Width=180,MaxLength=48,AccessibleName="LOT"};
                var warehouse=new TextBox {Text="SYN-WH-A",Width=180,MaxLength=48,AccessibleName="Skladišče"};
                var qty=new NumericUpDown {Minimum=1,Maximum=1000000,Value=10,Width=125,AccessibleName="Količina"};
                var cost=new NumericUpDown {Minimum=1,Maximum=10000000,Value=1250,Width=125,AccessibleName="Nabavna cena v centih"};
                var rate=new NumericUpDown {Minimum=0,Maximum=10000,Value=2200,Width=125,AccessibleName="Testni DDV v bazičnih točkah"};
                fields.Controls.AddRange([Labeled("Dobavitelj SYN-SUP-",supplier),Labeled("Artikel SYN-",sku),Labeled("LOT",lot),
                    Labeled("Skladišče",warehouse),Labeled("Količina",qty),Labeled("Cena (centi/kos)",cost),Labeled("DDV (2200 = 22 %)",rate)]);
                var ok=ActionButton("Ustvari naročilo QA");ok.DialogResult=DialogResult.OK;
                var cancel=ActionButton("Prekliči");cancel.DialogResult=DialogResult.Cancel;
                fields.Controls.AddRange([ok,cancel]);input.CancelButton=cancel;
                if(ShowProtectedDialog(input)!=DialogResult.OK)continue;
                RequireSame();
                var move=new EncryptedLedgerStore.StockMove(Id(),sku.Text.Trim(),lot.Text.Trim(),"-","-",warehouse.Text.Trim(),(int)qty.Value,Token("SYN-DOC-"));
                store.CreatePurchaseOrder(auth,company,new(Id(),supplier.Text.Trim(),Token("SYN-PO-"),move,(long)cost.Value,(int)rate.Value));
                continue;
            }
            if(list.SelectedIndex<0)continue;
            var selected=store.ReadPurchases(auth,company).Single(x=>x.Order.Id==rows[list.SelectedIndex].Order.Id);
            if(action is "return" or "refund")
            {
                bool refund=action=="refund";
                long maximum=refund?selected.RefundDue:selected.Order.Receipt.Quantity-selected.Returned;
                if(selected.Invoice is null||maximum<=0)continue;
                using var dialog=new Form {Text=refund?"Prejeto povračilo QA":"Vračilo in dobropis QA",Size=new Size(620,380),StartPosition=FormStartPosition.CenterParent};
                var fields=new FlowLayoutPanel {Dock=DockStyle.Fill,FlowDirection=FlowDirection.TopDown,AutoScroll=true,WrapContents=false,Padding=new Padding(12),BackColor=Surface,ForeColor=TextInk};
                dialog.Controls.Add(fields);
                var number=new TextBox {Width=240,MaxLength=48,Text=Token(refund?"SYN-RF-":"SYN-CN-")};
                var value=new NumericUpDown {Minimum=1,Maximum=maximum,Value=maximum,Width=170};
                var summary=new Label {Width=550,Height=80};
                void Preview()
                {
                    long count=(long)value.Value;
                    var m=selected.Order.Receipt;
                    long vat=(long)(((Int128)selected.Invoice.Tax*(selected.Returned+count)+m.Quantity/2)/m.Quantity)-selected.Corrections.Sum(x=>x.Tax);
                    summary.Text=refund?$"Prejeto {Money(count)}. Brez dejanskega bančnega prenosa.":
                        $"{m.Sku} · {m.Lot} · {m.To}\r\nNeto {Money(count*selected.Order.UnitCents)} · DDV {Money(vat)} · dobropis {Money(count*selected.Order.UnitCents+vat)}";
                }
                value.ValueChanged+=(_,_)=>Preview();Preview();
                var apply=ActionButton("Potrdi QA");apply.DialogResult=DialogResult.OK;
                var back=ActionButton("Prekliči");back.DialogResult=DialogResult.Cancel;dialog.CancelButton=back;
                fields.Controls.AddRange([Labeled("Listina",number),Labeled(refund?"Prejeti znesek v centih":"Vrnjeni kosi",value),summary,apply,back]);
                if(ShowProtectedDialog(dialog)!=DialogResult.OK)continue;
                RequireSame();
                store.CorrectSupplier(auth,company,selected.Order.Id,Id(),number.Text.Trim(),refund?0:(int)value.Value,
                    refund?(long)value.Value:0,refund?null:Id(),refund?null:Token("SYN-DOC-"));
                continue;
            }
            if(action=="document")
            {
                using var archive=new Form {Text="Šifrirani dokumentni arhiv · QA",Size=new Size(820,550),StartPosition=FormStartPosition.CenterParent};
                var content=new TextBox {Dock=DockStyle.Fill,Multiline=true,ReadOnly=true,ScrollBars=ScrollBars.Both,WordWrap=true,AccessibleName="Preverjeni arhivski dokumenti in SHA256"};
                var entries=new List<string>();
                void Add(string id)
                {
                    var value=store.ReadPurchaseDocument(auth,company,id).Split(' ');
                    entries.Add("SHA256 "+value[0]+"\r\n"+System.Text.Encoding.UTF8.GetString(Convert.FromBase64String(value[1])));
                }
                Add(selected.Order.Id);
                if(selected.Receipt is { } receipt)entries.Add("SHA256 "+receipt.DocumentHash+"\r\n"+System.Text.Encoding.ASCII.GetString(Convert.FromBase64String(receipt.DocumentBase64)));
                if(selected.Invoice is { } invoice)Add(invoice.Id);
                foreach(var payment in selected.Payments)Add(payment.Id);
                foreach(var correction in selected.Corrections)Add(correction.Id);
                content.Text=string.Join("\r\n\r\n",entries);archive.Controls.Add(content);
                ShowProtectedDialog(archive);continue;
            }
            if(action!="next")continue;
            using var confirm=new Form {Text="Potrditev sintetičnega poslovnega dogodka",Size=new Size(650,330),StartPosition=FormStartPosition.CenterParent};
            var panel=new FlowLayoutPanel {Dock=DockStyle.Fill,FlowDirection=FlowDirection.TopDown,WrapContents=false,
                Padding=new Padding(16),AutoScroll=true,BackColor=Surface,ForeColor=TextInk};
            confirm.Controls.Add(panel);
            long net=checked(selected.Order.UnitCents*selected.Order.Receipt.Quantity);
            long tax=checked((net*selected.Order.RateBps+5000)/10000);
            var doc=new TextBox {Width=260,MaxLength=48,AccessibleName="Sintetična številka listine"};
            var amount=new NumericUpDown {Minimum=1,Maximum=Math.Max(1L,selected.Outstanding),Value=Math.Max(1L,selected.Outstanding),
                Width=150,AccessibleName="Plačilo v centih"};
            string description;
            if(selected.Receipt is null)description=$"Prevzem {selected.Order.Receipt.Quantity} kos · {Money(net)}. Zaloga se poveča, nastane prehodna obveznost.";
            else if(selected.Invoice is null)
            {
                description=$"Račun: neto {Money(net)} · DDV {Money(tax)} · skupaj {Money(net+tax)}. Zapre prehodni konto, zaloga ostane nespremenjena.";
                doc.Text=Token("SYN-INV-");panel.Controls.Add(Labeled("Številka računa QA",doc));
            }
            else
            {
                if(selected.Outstanding<=0)continue;
                description=$"Odprto {Money(selected.Outstanding)}. Lokalno knjiženje plačila, brez bančnega nakazila.";
                doc.Text=Token("SYN-PAY-");panel.Controls.Add(Labeled("Listina plačila QA",doc));
                panel.Controls.Add(Labeled("Znesek plačila (centi)",amount));
            }
            panel.Controls.Add(new Label {Width=540,Height=65,Text=description});
            var submit=ActionButton("Potrdi knjiženje QA");submit.DialogResult=DialogResult.OK;
            var abort=ActionButton("Prekliči");abort.DialogResult=DialogResult.Cancel;
            panel.Controls.AddRange([submit,abort]);confirm.CancelButton=abort;
            if(ShowProtectedDialog(confirm)!=DialogResult.OK)continue;
            RequireSame();
            if(selected.Receipt is null)store.ReceivePurchase(auth,company,selected.Order.Id);
            else if(selected.Invoice is null)store.PostSupplierInvoice(auth,company,selected.Order.Id,Id(),doc.Text.Trim(),net,tax);
            else store.PaySupplierInvoice(auth,company,selected.Order.Id,Id(),doc.Text.Trim(),(long)amount.Value);
        }
    }

    private void ReviewPurchaseGroups()
    {
        var (store,auth,company)=ActiveCompany();
        void RequireSame()
        {
            var current=ActiveCompany();
            if(current.CompanyId!=company||current.Session!=auth||current.Store!=store)throw new UnauthorizedAccessException();
        }
        string Id()=>Guid.NewGuid().ToString("D");
        string Token(string prefix)=>prefix+Guid.NewGuid().ToString("N")[..12].ToUpperInvariant();
        while(true)
        {
            RequireSame();
            var groups=store.ReadPurchaseGroups(auth,company);
            var rows=groups.SelectMany(g=>g.Group.Lines.Select(l=>(Group:g,Line:l))).ToArray();
            using var form=new Form {Text="Večpostavkovna nabava · sintetični QA",Size=new Size(850,650),StartPosition=FormStartPosition.CenterParent};
            var panel=new FlowLayoutPanel {Dock=DockStyle.Fill,FlowDirection=FlowDirection.TopDown,WrapContents=false,AutoScroll=true,Padding=new Padding(12),BackColor=Surface};
            form.Controls.Add(panel);
            var mode=new ComboBox {Width=150,DropDownStyle=ComboBoxStyle.DropDownList,AccessibleName="Raven podrobnosti"};
            mode.Items.AddRange(["Osnovno","Običajno","Napredno"]);mode.SelectedIndex=0;
            panel.Controls.Add(Labeled("Podrobnosti",mode));
            var list=new ListBox {Width=780,Height=180,AccessibleName="Postavke nabavnih naročil"};panel.Controls.Add(list);
            var detail=new TextBox {Width=780,Height=86,Multiline=true,ReadOnly=true,ScrollBars=ScrollBars.Vertical,AccessibleName="Naročeno, rezervirano in prevzeto"};
            panel.Controls.Add(detail);
            var qty=new NumericUpDown {Minimum=1,Maximum=1000000,Width=120,AccessibleName="Količina delnega prevzema"};
            panel.Controls.Add(Labeled("Količina za rezervacijo",qty));
            var create=ActionButton("Novo naročilo");var reserve=ActionButton("Pripravi delni prevzem");
            var attach=ActionButton("Uvozi testno listino");var archive=ActionButton("Odpri arhiv");var close=ActionButton("Zapri");
            var buttons=new FlowLayoutPanel {AutoSize=true,WrapContents=true,MaximumSize=new Size(780,0)};
            buttons.Controls.AddRange([create,reserve,attach,archive,close]);panel.Controls.Add(buttons);
            string action="";
            void Choose(string value){action=value;form.DialogResult=DialogResult.OK;}
            create.Click+=(_,_)=>Choose("create");reserve.Click+=(_,_)=>Choose("reserve");
            attach.Click+=(_,_)=>Choose("attach");archive.Click+=(_,_)=>Choose("archive");close.DialogResult=DialogResult.Cancel;form.CancelButton=close;
            foreach(var r in rows)list.Items.Add($"{r.Group.Group.Document} · {r.Line.Sku} · {r.Line.Quantity} kos");
            void Refresh()
            {
                bool selected=list.SelectedIndex>=0;reserve.Enabled=attach.Enabled=archive.Enabled=selected;
                if(!selected){detail.Text="Ustvarite naročilo z eno ali več postavkami.";return;}
                var r=rows[list.SelectedIndex];int remaining=r.Line.Quantity-r.Group.Reserved(r.Line.Id);
                qty.Maximum=Math.Max(1,remaining);qty.Value=Math.Max(1,remaining);reserve.Enabled=remaining>0;
                detail.Text=$"Naročeno {r.Line.Quantity}; rezervirano {r.Group.Reserved(r.Line.Id)}; prevzeto {r.Group.Received(r.Line.Id)}; prosto {remaining}.";
                if(mode.SelectedIndex>0)detail.AppendText($"\r\n{r.Line.Lot}, {r.Line.Warehouse}; {r.Line.UnitCents} centov/kos, DDV {r.Line.RateBps/100m:N2}%.");
                if(mode.SelectedIndex==2)detail.AppendText($"\r\nPovezani delni dokumenti: {r.Group.Slices.Count}; odprte obveznosti {r.Group.Slices.Sum(x=>x.Slice.Outstanding)} centov.");
            }
            list.SelectedIndexChanged+=(_,_)=>Refresh();mode.SelectedIndexChanged+=(_,_)=>Refresh();
            if(rows.Length>0)list.SelectedIndex=0;Refresh();
            if(ShowProtectedDialog(form)!=DialogResult.OK)return;RequireSame();
            if(action=="create")
            {
                using var input=new Form {Text="Novo večpostavkovno naročilo QA",Size=new Size(780,420),StartPosition=FormStartPosition.CenterParent};
                var fields=new FlowLayoutPanel {Dock=DockStyle.Fill,FlowDirection=FlowDirection.TopDown,WrapContents=false,AutoScroll=true,Padding=new Padding(12),BackColor=Surface};
                input.Controls.Add(fields);
                var supplier=new TextBox {Text="SYN-SUP-01",Width=180,MaxLength=48,AccessibleName="Dobavitelj"};fields.Controls.Add(Labeled("Dobavitelj",supplier));
                fields.Controls.Add(new Label {AutoSize=true,Text="Vsaka vrstica: artikel; količina; cena v centih; DDV v bazičnih točkah. Največ 20 vrstic."});
                var lines=new TextBox {Width=700,Height=150,Multiline=true,ScrollBars=ScrollBars.Vertical,AccessibleName="Postavke naročila",Text="SYN-ART-02;10;1250;2200\r\nSYN-ART-03;3;1000;950"};
                fields.Controls.Add(lines);
                var ok=ActionButton("Shrani naročilo QA");ok.DialogResult=DialogResult.OK;fields.Controls.Add(ok);
                var cancel=ActionButton("Prekliči");cancel.DialogResult=DialogResult.Cancel;fields.Controls.Add(cancel);input.CancelButton=cancel;
                if(ShowProtectedDialog(input)!=DialogResult.OK)continue;RequireSame();
                var parsed=lines.Lines.Where(x=>!string.IsNullOrWhiteSpace(x)).Select(row=>{
                    var p=row.Split(';',StringSplitOptions.TrimEntries);
                    if(p.Length!=4||!int.TryParse(p[1],out var n)||!long.TryParse(p[2],out var cost)||!int.TryParse(p[3],out var rate))throw new ArgumentException("Neveljavna postavka");
                    return new EncryptedLedgerStore.PurchaseLine(Id(),p[0],Token("SYN-LOT-"),"SYN-WH-A",n,cost,rate);
                }).ToArray();
                store.CreatePurchaseGroup(auth,company,new(Id(),supplier.Text.Trim(),Token("SYN-PO-"),parsed));continue;
            }
            if(list.SelectedIndex<0)continue;
            var selected=rows[list.SelectedIndex];
            if(action=="reserve")
            {
                store.ReservePurchaseSlice(auth,company,selected.Group.Group.Id,selected.Line.Id,Id(),Id(),Token("SYN-PO-"),Token("SYN-DOC-"),(int)qty.Value);
                // The existing purchase screen explicitly confirms receipt and all postings.
                MessageBox.Show("Delni prevzem je rezerviran. Vrnite se v Nabavo in potrdite prevzem povezanega dokumenta.","FinAI QA");
            }
            else if(action=="attach")
            {
                using var picker=new OpenFileDialog {Filter="Sintetično besedilo (*.txt)|*.txt",CheckFileExists=true,Multiselect=false,Title="Izberi izključno sintetični dokument QA"};
                if(picker.ShowDialog()!=DialogResult.OK)continue;RequireSame();
                using var file=new FileStream(picker.FileName,FileMode.Open,FileAccess.Read,FileShare.Read);
                if(file.Length is <1 or >6000)throw new ArgumentException("Največ 6000 bajtov");
                var bytes=new byte[(int)file.Length];file.ReadExactly(bytes);
                store.ImportPurchaseAttachment(auth,company,selected.Group.Group.Id,Id(),Token("SYN-DOC-"),bytes);
            }
            else if(action=="archive")
            {
                using var archiveForm=new Form {Text="Šifrirani arhiv naročila QA",Size=new Size(760,470),StartPosition=FormStartPosition.CenterParent};
                var content=new TextBox {Dock=DockStyle.Fill,Multiline=true,ReadOnly=true,ScrollBars=ScrollBars.Vertical,AccessibleName="Povezane listine in kontrolne vsote"};
                content.Text=string.Join("\r\n",selected.Group.Slices.Select(x=>x.Slice.Order.Document))+"\r\n"+string.Join("\r\n\r\n",store.ReadPurchaseAttachments(auth,company,selected.Group.Group.Id).Select(x=>x.Name+" SHA256 "+x.Hash+"\r\n"+System.Text.Encoding.UTF8.GetString(Convert.FromBase64String(x.Base64))));
                archiveForm.Controls.Add(content);ShowProtectedDialog(archiveForm);
            }
        }
    }

    private void ReviewStock(bool valued)
    {
        var (store,auth,company)=ActiveCompany();
        var valuedSnapshot=valued?store.ReadValuedStock(auth,company):null;
        var snapshot=valued?null:store.ReadStock(auth,company);
        using var box=new Form {Text=valued?"Sintetična vrednostna zaloga":"Sintetična količinska skladiščna evidenca",Width=850,Height=750,
            StartPosition=FormStartPosition.CenterParent,MinimizeBox=false,MaximizeBox=false};
        var flow=new FlowLayoutPanel {Dock=DockStyle.Fill,FlowDirection=FlowDirection.TopDown,WrapContents=false,
            Padding=new Padding(16),AutoScroll=true};box.Controls.Add(flow);
        flow.Controls.Add(new Label {Width=740,Height=48,Text=valued?"Samo QA: fiksna nabavna cena po LOT, prejem in izdaja knjižena brez DDV; prenos brez temeljnice. Ločeno od starih količinskih zapisov.":"Samo testne količine. Evidenca je ločena od vrednostne zaloge in glavne knjige. Dokument je referenca, ne naložena datoteka."});
        var balance=new ListBox {Width=740,Height=135,AccessibleName="Zaloge po skladišču, LOT in seriji"};
        if(valued)
        {
            foreach(var v in valuedSnapshot!.Balances.Take(500))
            {
                var b=v.Stock;
                balance.Items.Add($"{b.Warehouse} · {b.Sku} · {b.Lot} · {b.Serial} · {b.Quantity} kos · rezervirano {v.Reserved} · prosto {v.Available} · {v.ValueCents/100m:N2} EUR");
            }
        }
        else foreach(var b in snapshot!.Balances.Take(500))
            balance.Items.Add($"{b.Warehouse} · {b.Sku} · {b.Lot} · {b.Serial} · {b.Quantity} kos");
        if(balance.Items.Count==0)balance.Items.Add("Ni zaloge.");
        if((valued?valuedSnapshot!.Balances.Count:snapshot!.Balances.Count)>500)balance.Items.Add("Prvih 500 vrstic (testna omejitev prikaza).");
        flow.Controls.Add(balance);
        var history=new ListBox {Width=740,Height=105,AccessibleName="Zadnjih 50 skladiščnih dokumentov"};
        var archived=valuedSnapshot?.Moves.TakeLast(50).Reverse().ToArray() ?? [];
        foreach(var m in (valued?archived.Select(v=>v.Move):snapshot!.Moves.TakeLast(50).Reverse()))
            history.Items.Add($"{m.Document} · {m.From} → {m.To} · {m.Sku} · {m.Lot} · {m.Serial} · {m.Quantity} kos");
        if(history.Items.Count==0)history.Items.Add("Ni premikov.");
        flow.Controls.Add(history);
        if(valued)
        {
            var documentView=new Button {Text="Preberi shranjeni QA dokument",Width=270,Height=35,Enabled=false};
            history.SelectedIndexChanged+=(_,_)=>documentView.Enabled=history.SelectedIndex>=0 && history.SelectedIndex<archived.Length;
            documentView.Click+=(_,_)=>Guard(()=>{
                var current=ActiveCompany();
                if(current.CompanyId!=company || current.Session!=auth || current.Store!=store)throw new UnauthorizedAccessException();
                var selected=archived[history.SelectedIndex];
                var fresh=store.ReadValuedStock(auth,company).Moves.Single(x=>x.Move.Reference==selected.Move.Reference);
                MessageBox.Show(box,System.Text.Encoding.ASCII.GetString(Convert.FromBase64String(fresh.DocumentBase64))+
                    "\nSHA256: "+fresh.DocumentHash,"Šifrirani arhiv · QA",MessageBoxButtons.OK,MessageBoxIcon.Information);
            },"Dokument ni dostopen.");
            flow.Controls.Add(documentView);
        }
        var direction=new ComboBox {DropDownStyle=ComboBoxStyle.DropDownList,Width=170,AccessibleName="Vrsta premika"};
        direction.Items.AddRange(["Prejem","Prenos","Izdaja"]);direction.SelectedIndex=0;
        var sku=new TextBox {Text="SYN-PRODUCT-01",Width=150,MaxLength=48,AccessibleName="Sintetični artikel"};
        var lot=new TextBox {Text="SYN-LOT-01",Width=150,MaxLength=48,AccessibleName="LOT"};
        var serial=new TextBox {Text="-",Width=150,MaxLength=48,AccessibleName="Serijska številka ali pomišljaj"};
        var from=new TextBox {Text="SYN-WH-A",Width=150,MaxLength=48,AccessibleName="Izvorno skladišče"};
        var to=new TextBox {Text="SYN-WH-B",Width=150,MaxLength=48,AccessibleName="Ciljno skladišče"};
        var quantity=new NumericUpDown {Minimum=1,Maximum=1000000,Value=1,Width=110,AccessibleName="Količina kosov"};
        var doc=new TextBox {Text="SYN-DOC-"+Guid.NewGuid().ToString("N")[..12].ToUpperInvariant(),Width=230,MaxLength=48,AccessibleName="Referenca dokumenta"};
        var cost=new NumericUpDown {Minimum=1,Maximum=10000000,Value=1250,Width=110,AccessibleName="Nabavna cena na kos v centih"};
        var inputs=new FlowLayoutPanel {Width=740,Height=190,AutoScroll=true,WrapContents=true};
        inputs.Controls.Add(Labeled("Premik",direction));inputs.Controls.Add(Labeled("Artikel",sku));
        inputs.Controls.Add(Labeled("LOT",lot));inputs.Controls.Add(Labeled("Serija ali -",serial));
        inputs.Controls.Add(Labeled("Iz skladišča",from));inputs.Controls.Add(Labeled("V skladišče",to));
        inputs.Controls.Add(Labeled("Količina",quantity));inputs.Controls.Add(Labeled("Dokument",doc));
        if(valued)inputs.Controls.Add(Labeled("Cena prejema (centi/kos)",cost));
        flow.Controls.Add(inputs);
        void DirectionChanged(){from.Enabled=direction.SelectedIndex!=0;to.Enabled=direction.SelectedIndex!=2;cost.Enabled=direction.SelectedIndex==0;}
        direction.SelectedIndexChanged+=(_,_)=>DirectionChanged();DirectionChanged();
        var actions=new FlowLayoutPanel {Width=740,Height=55};
        var submit=new Button {Text="Potrdi sintetični premik",Width=250,Height=42,DialogResult=DialogResult.OK};
        var cancel=new Button {Text="Zapri",Width=110,Height=42,DialogResult=DialogResult.Cancel};
        actions.Controls.Add(submit);actions.Controls.Add(cancel);flow.Controls.Add(actions);box.CancelButton=cancel;
        if(ShowProtectedDialog(box)!=DialogResult.OK)return;
        var live=ActiveCompany();
        if(live.CompanyId!=company || live.Session!=auth || live.Store!=store)throw new UnauthorizedAccessException();
        var move=new EncryptedLedgerStore.StockMove(Guid.NewGuid().ToString("D"),sku.Text.Trim(),lot.Text.Trim(),serial.Text.Trim(),
            direction.SelectedIndex==0?"-":from.Text.Trim(),direction.SelectedIndex==2?"-":to.Text.Trim(),(int)quantity.Value,doc.Text.Trim());
        if(valued)
        {
            var saved=store.PostValuedStock(auth,company,move,direction.SelectedIndex==0?(long)cost.Value:0);
            message.Text=$"Vrednostni premik QA evidentiran. {saved.UnitCents*move.Quantity/100m:N2} EUR; dokument {move.Document}.";
        }
        else
        {
            store.PostStockMove(auth,company,move);
            var after=store.ReadStock(auth,company);
            message.Text=$"Skladiščni premik QA evidentiran. {after.Moves.Count} premikov, {after.Balances.Count} odprtih količinskih postavk.";
        }
    }

    private void ReviewAdvance()
    {
        var (store,auth,company)=ActiveCompany();
        if(orders.SelectedIndex<0 || orders.SelectedIndex>=draftIds.Count)
            throw new InvalidOperationException("Select order");
        var id=draftIds[orders.SelectedIndex];
        var draft=store.ListSyntheticOrderDrafts(auth,company).Single(d=>d.DraftId==id);
        var a=store.ReadAdvance(auth,company,id);
        var invoice=store.ReadCreditDraft(auth,company,id);
        using var box=new Form {Text="Prejeti avans · samo QA",Width=620,Height=460,
            StartPosition=FormStartPosition.CenterParent,MinimizeBox=false,MaximizeBox=false};
        var flow=new FlowLayoutPanel {Dock=DockStyle.Fill,Padding=new Padding(16),AutoScroll=true};box.Controls.Add(flow);
        var caption=new Label {Width=520,Height=80};flow.Controls.Add(caption);
        var submit=new Button {Width=220,Height=42,DialogResult=DialogResult.OK};
        var cancel=new Button {Text="Zapri",Width=110,Height=42,DialogResult=DialogResult.Cancel};
        var amount=new NumericUpDown {Minimum=1,Maximum=Math.Min(draft.TotalCents,1000000000),Value=1,Width=150,AccessibleName="Neto avans v centih"};
        var rate=new NumericUpDown {Minimum=0,Maximum=100,Value=22,DecimalPlaces=2,Width=125,AccessibleName="Testni DDV"};
        int? firstRate=store.OriginalAdvanceRate(auth,company,id);
        var refund=new CheckBox {Text="Vračilo avansa",AutoSize=true,Enabled=a!=null};
        if(invoice is null)
        {
            if(invoice is not null || store.ReadPaidDraft(auth,company,id) is not null)
            {message.Text="Avans je dovoljen samo pred izdajo računa.";return;}
            flow.Controls.Add(Labeled("Neto avans (centi)",amount)); flow.Controls.Add(Labeled("Testni DDV (%)",rate));
            if(firstRate.HasValue)
            {
                rate.Value=firstRate.Value/100m;rate.Enabled=false;flow.Controls.Add(refund);
            }
            submit.Text="Potrdi prejeti avans QA";
            void Preview()
            {
                long before=a?.Net??0,delta=(long)amount.Value*(refund.Checked?-1:1);
                long after=before+delta;
                submit.Enabled=after>=0&&after<=Math.Min(1000000000L,draft.TotalCents);
                submit.Text=refund.Checked?"Potrdi vračilo QA":"Potrdi prejem QA";
                long vat=(after*(long)(rate.Value*100m)+5000)/10000;
                caption.Text=submit.Enabled?$"Sprememba z DDV {(delta+vat-(a?.Vat??0))/100m:N2} EUR. Stanje po knjiženju {(after+vat)/100m:N2} EUR. Brez bančnih prenosov.":"Znesek presega avans ali preostanek osnutka.";
            }
            refund.CheckedChanged+=(_,_)=>Preview();amount.ValueChanged+=(_,_)=>Preview();rate.ValueChanged+=(_,_)=>Preview();Preview();
        }
        else
        {
            if(a is null){message.Text="Ni odprtega avansa.";return;}
            caption.Text=$"Prejeti avans {a.Gross/100m:N2} EUR (DDV {a.Vat/100m:N2}). "+
                (a.AppliedJournalId is not null?"Že poravnan.":invoice is null?"Najprej ustvarite račun na odloženo plačilo.":"Poravnava zmanjša terjatev brez novega denarnega toka.");
            submit.Text="Poravnaj avans z računom";submit.Enabled=invoice is not null && a.AppliedJournalId is null && a.Gross<=invoice.Outstanding;
        }
        flow.Controls.Add(submit);flow.Controls.Add(cancel);box.CancelButton=cancel;
        if(ShowProtectedDialog(box)!=DialogResult.OK)return;
        var live=ActiveCompany();
        if(live.CompanyId!=company || live.Session!=auth || live.Store!=store)throw new UnauthorizedAccessException();
        if(invoice!=null)store.ApplyAdvance(auth,company,id);
        else if(firstRate.HasValue)store.ChangeAdvance(auth,company,id,Guid.NewGuid().ToString("D"),(long)amount.Value*(refund.Checked?-1:1));
        else store.ReceiveAdvance(auth,company,id,(long)amount.Value,(int)(rate.Value*100m));
        message.Text=invoice!=null?"Avans poravnan z računom.":refund.Checked?"Vračilo avansa evidentirano.":"Prejem avansa evidentiran.";
    }

    private void ReviewCreditNote()
    {
        var (store,auth,company)=ActiveCompany();
        if(orders.SelectedIndex<0 || orders.SelectedIndex>=draftIds.Count)
            throw new InvalidOperationException("Select order");
        var id=draftIds[orders.SelectedIndex];
        var invoice=store.ReadCreditDraft(auth,company,id) ?? throw new InvalidOperationException("No credit invoice");
        if(invoice.ReturnedUnits>=invoice.TotalUnits || invoice.Outstanding<=0)
        { message.Text="Ni odprte količine oziroma terjatve za dobropis brez izplačila."; return; }
        using var box=new Form { Text="Dobropis in vračilo artikla · QA",Width=570,Height=330,
            StartPosition=FormStartPosition.CenterParent,MinimizeBox=false,MaximizeBox=false };
        var flow=new FlowLayoutPanel { Dock=DockStyle.Fill,Padding=new Padding(16),AutoScroll=true }; box.Controls.Add(flow);
        flow.Controls.Add(new Label { Width=480,Height=65,Text=$"Odprto {invoice.Outstanding/100m:N2} EUR · preostala količina {invoice.TotalUnits-invoice.ReturnedUnits}. Samo zmanjšanje terjatve, brez izplačila." });
        var quantity=new NumericUpDown { Minimum=1,Maximum=invoice.TotalUnits-invoice.ReturnedUnits,Value=1,Width=125,AccessibleName="Količina za vračilo" };
        flow.Controls.Add(Labeled("Vrnjeni kosi",quantity));
        var preview=new Label { Width=480,Height=64 };
        var ok=new Button { Text="Potrdi dobropis QA",Width=210,Height=42,DialogResult=DialogResult.OK };
        var cancel=new Button { Text="Prekliči",Width=110,Height=42,DialogResult=DialogResult.Cancel };
        flow.Controls.Add(preview);flow.Controls.Add(ok);flow.Controls.Add(cancel); box.CancelButton=cancel;
        void Preview()
        {
            var n=EncryptedLedgerStore.CalculateCreditNote(invoice,(int)quantity.Value);
            ok.Enabled=n.Gross<=invoice.Outstanding;
            preview.Text=$"Dobropis {n.Gross/100m:N2} EUR (DDV {n.Vat/100m:N2}) · vrnjena zaloga {n.Cost/100m:N2} EUR."+
                (ok.Enabled?"":" Znesek presega terjatev.");
        }
        quantity.ValueChanged+=(_,_)=>Preview();Preview();
        if(ShowProtectedDialog(box)!=DialogResult.OK)return;
        var live=ActiveCompany();
        if(live.CompanyId!=company || live.Session!=auth || live.Store!=store)throw new UnauthorizedAccessException();
        store.PostCreditNote(auth,company,id,Guid.NewGuid().ToString("D"),(int)quantity.Value);
        var after=store.ReadCreditDraft(auth,company,id) ?? throw new InvalidDataException("Missing receipt");
        message.Text=$"Dobropis QA knjižen. Skupni dobropisi {after.Credited/100m:N2} EUR · odprto {after.Outstanding/100m:N2} EUR.";
    }

    private void ReviewPeriodClose()
    {
        var (store,auth,company)=ActiveCompany();
        var prior=store.ReadClosedThrough(auth,company);
        using var box=new Form {Text="Zaprtje sintetičnega obdobja",Width=580,Height=285,
            StartPosition=FormStartPosition.CenterParent,MinimizeBox=false,MaximizeBox=false};
        var flow=new FlowLayoutPanel {Dock=DockStyle.Fill,Padding=new Padding(16),AutoScroll=true};box.Controls.Add(flow);
        flow.Controls.Add(new Label {Width=490,Height=85,Text=$"Zaprto do: {prior??"še ni zaprto"} (UTC). Skrbniško zaprtje je nepovratno; zaprtje trenutnega meseca prepreči vsa nadaljnja knjiženja do naslednjega meseca. Samo QA."});
        var month=new DateTimePicker {Format=DateTimePickerFormat.Custom,CustomFormat="yyyy-MM",ShowUpDown=true,
            MaxDate=DateTime.UtcNow.Date,Value=DateTime.UtcNow.Date.AddMonths(-1),Width=160,AccessibleName="Zapri do meseca UTC"};
        flow.Controls.Add(Labeled("Zapri do (vključno)",month));
        var ok=new Button {Text="Trajno zapri obdobje QA",Width=230,Height=42,DialogResult=DialogResult.OK};
        var cancel=new Button {Text="Prekliči",Width=110,Height=42,DialogResult=DialogResult.Cancel};
        flow.Controls.Add(ok);flow.Controls.Add(cancel);box.CancelButton=cancel;
        if(ShowProtectedDialog(box)!=DialogResult.OK)return;
        var live=ActiveCompany();
        if(live.CompanyId!=company || live.Session!=auth || live.Store!=store)throw new UnauthorizedAccessException();
        string through=month.Value.ToString("yyyy-MM",CultureInfo.InvariantCulture);
        store.ClosePeriod(auth,company,through);
        message.Text=$"Sintetično obdobje zaprto do {through} (UTC).";
    }

    private void ReturnPaidOrder()
    {
        var (store,auth,company)=ActiveCompany();
        if (orders.SelectedIndex<0 || orders.SelectedIndex>=draftIds.Count)
            throw new InvalidOperationException("Select a synthetic order");
        var id=draftIds[orders.SelectedIndex];
        var sale=store.ReadPaidDraft(auth,company,id)
            ?? throw new InvalidOperationException("Original sale not posted");
        var returned=store.ReadPaidReturn(auth,company,id);
        if (returned is null)
        {
            using var confirm=new Form { Text="Celotno vračilo prodaje · samo QA", Width=530, Height=240,
                StartPosition=FormStartPosition.CenterParent, MinimizeBox=false, MaximizeBox=false };
            var flow=new FlowLayoutPanel { Dock=DockStyle.Fill, Padding=new Padding(16), AutoScroll=true };
            confirm.Controls.Add(flow);
            flow.Controls.Add(new Label { Width=460, Height=82,
                Text=$"Vračilo kupcu {(sale.Sale.Revenue+sale.Sale.OutputTax)/100m:N2} EUR; na zalogo {sale.Sale.Cost/100m:N2} EUR. Nabava in plačilo dobavitelju ostaneta. Samo lokalni sintetični zapis; brez dejanskega plačila." });
            var ok=new Button { Text="Potrdi celotno vračilo", Width=210, Height=42, DialogResult=DialogResult.OK };
            var cancel=new Button { Text="Prekliči", Width=110, Height=42, DialogResult=DialogResult.Cancel };
            flow.Controls.Add(ok); flow.Controls.Add(cancel); confirm.CancelButton=cancel;
            if (ShowProtectedDialog(confirm)!=DialogResult.OK) return;
            var live=ActiveCompany();
            if (!ReferenceEquals(live.Store,store) || !ReferenceEquals(live.Session,auth) || live.CompanyId!=company)
                throw new UnauthorizedAccessException("Local context changed");
            returned=store.PostPaidReturn(auth,company,id);
        }
        using var detail=new SyntheticJournalDetailDialog(store.ReadJournalDetail(auth,company,returned));
        ShowProtectedDialog(detail);
        if (session is not null && session.IsActive)
            message.Text="Celotno sintetično vračilo knjiženo; izvorna temeljnica ohranjena.";
    }

    private void ShowPaidReceipt(EncryptedLedgerStore store, EncryptedLedgerStore.Session auth,
        string company, EncryptedLedgerStore.PaidDraftReceipt receipt)
    {
        var live=ActiveCompany();
        if (!ReferenceEquals(live.Store,store) || !ReferenceEquals(live.Session,auth) ||
            live.CompanyId!=company) throw new UnauthorizedAccessException("Local context changed");
        using var detail=new SyntheticJournalDetailDialog(store.ReadJournalDetail(auth,company,receipt.JournalId));
        ShowProtectedDialog(detail);
        if (session is not null && session.IsActive)
            message.Text=$"Knjiženo (QA) · izid {receipt.Sale.Result/100m:N2} EUR · DDV {receipt.Sale.TaxDue/100m:N2} EUR · denar {receipt.Sale.Cash/100m:N2} EUR.";
    }

    private void PreparePreviewAccounts()
    {
        var (store, localSession, companyId) = ActiveCompany();
        store.EnsureSyntheticPreviewAccounts(localSession, companyId);
        message.Text = "Pripravljena sta fiksna izmišljena konta 1200 in 2600. Brez knjiženja.";
    }

    private void ReviewJournal()
    {
        var (store, localSession, companyId) = ActiveCompany();
        var cents = decimal.ToInt64(journalCents.Value);
        var result = store.Preview(localSession, companyId, [
            new EncryptedLedgerStore.Line("1200", cents, 0),
            new EncryptedLedgerStore.Line("2600", 0, cents)
        ]);
        if (result.PostingAllowed || result.DebitCents != result.CreditCents)
            throw new InvalidDataException("Synthetic preview must never post");
        var euros = (result.DebitCents / 100m).ToString("N2",
            CultureInfo.GetCultureInfo("sl-SI"));
        message.Text = $"Preverjeno {result.LineCount} demo postavki: breme = dobro = {euros} EUR. NI KNJIŽENO.";
    }

    private void ShowJournalHistory()
    {
        var (store, localSession, companyId) = ActiveCompany();
        using var dialog = new SyntheticJournalHistoryDialog((from, until) =>
        {
            var (currentStore, currentSession, currentCompany) = ActiveCompany();
            if (!ReferenceEquals(store,currentStore) || !ReferenceEquals(localSession,currentSession) || companyId != currentCompany)
                throw new UnauthorizedAccessException("Local context changed");
            return currentStore.ReadJournalHistory(currentSession,currentCompany,from,until);
        });
        ShowProtectedDialog(dialog);
        if (dialog.SelectedJournalId is not string id) return;
        var (detailStore, detailSession, detailCompany) = ActiveCompany();
        if (!ReferenceEquals(store,detailStore) || !ReferenceEquals(localSession,detailSession) || companyId != detailCompany)
            throw new UnauthorizedAccessException("Local context changed");
        using var detail = new SyntheticJournalDetailDialog(detailStore.ReadJournalDetail(detailSession,detailCompany,id));
        ShowProtectedDialog(detail);
    }

    private void ShowTrialBalance()
    {
        var (store, localSession, companyId) = ActiveCompany();
        var balance = store.ReadTrialBalance(localSession, companyId);
        string? selected;
        using (var dialog = new SyntheticTrialBalanceDialog(balance))
        {
            ShowProtectedDialog(dialog);
            selected = dialog.SelectedAccount;
        }
        if (selected is null) return;
        var (currentStore, currentSession, currentCompany) = ActiveCompany();
        if (!ReferenceEquals(store, currentStore) || !ReferenceEquals(localSession, currentSession) ||
            companyId != currentCompany) throw new UnauthorizedAccessException("Local context changed");
        using var card = new SyntheticAccountCardDialog(currentStore.ReadAccountCard(currentSession,currentCompany,selected));
        ShowProtectedDialog(card);
    }

    private void ExportBackup()
    {
        var (store, _, _) = ActiveCompany();
        using var picker = new SaveFileDialog
        {
            Title = "Nova šifrirana kopija izmišljenih naročil in testne zbirke",
            Filter = "FinAI šifrirana kopija (*.finai)|*.finai",
            DefaultExt = "finai", AddExtension = true,
            OverwritePrompt = false, CheckPathExists = true,
            FileName = "FinAI-sinteticni-trezor-" + DateTime.Now.ToString("yyyyMMdd-HHmm") + ".finai"
        };
        if (picker.ShowDialog(this) != DialogResult.OK) return;
        _ = ActiveCompany();
        // Strong native-only recovery phrase; never delivered to WebView2.
        using var recovery = new RecoveryPhraseDialog(confirm: true);
        if (ShowProtectedDialog(recovery) != DialogResult.OK) return;
        var (currentStore, _, _) = ActiveCompany();
        if (!ReferenceEquals(store, currentStore)) throw new UnauthorizedAccessException("Local session changed");
        PortableEncryptedLedgerBackup.Export(currentStore, picker.FileName, recovery.Passphrase);
        message.Text = "Šifrirana prenosna kopija ustvarjena. Obnovitveno frazo hrani ločeno.";
    }

    private void RestoreBackup()
    {
        if (ledger is not null) throw new InvalidOperationException("Logout before restore");
        var path = CheckedVaultPath();
        if (Directory.Exists(path) || File.Exists(path))
            throw new IOException("Never overwrite an existing encrypted vault");
        using var picker = new OpenFileDialog
        {
            Title = "Obnovi samo v še neobstoječ lokalni testni trezor",
            Filter = "FinAI šifrirana kopija (*.finai)|*.finai",
            CheckFileExists = true, Multiselect = false
        };
        if (picker.ShowDialog(this) != DialogResult.OK) return;
        using var recovery = new RecoveryPhraseDialog(confirm: false);
        if (recovery.ShowDialog(this) != DialogResult.OK) return;
        EnsureVaultParent(path);
        PortableEncryptedLedgerBackup.RestoreIntoNewDirectory(
            picker.FileName, path, recovery.Passphrase);
        message.Text = "Preverjena šifrirana kopija obnovljena v nov lokalni trezor. Prijavi se.";
    }
}
