using System;
using System.Collections.Generic;
using System.Drawing;
using System.Globalization;
using System.Windows.Forms;

namespace EIntegrator.Desktop;

internal sealed class SyntheticJournalHistoryDialog : Form
{
    internal string? SelectedJournalId { get; private set; }

    internal SyntheticJournalHistoryDialog(Func<DateTimeOffset?, DateTimeOffset?,
        IReadOnlyList<EncryptedLedgerStore.JournalHistoryRow>> load)
    {
        Text = "FinAI – dnevnik knjiženja (sintetično)";
        StartPosition = FormStartPosition.CenterParent;
        Size = new Size(1080,640);
        MinimumSize = new Size(760,440);
        BackColor = Color.FromArgb(8,23,36);
        ForeColor = Color.White;
        Font = new Font("Segoe UI",10);
        var culture = CultureInfo.GetCultureInfo("sl-SI");
        string Euros(long cents) => (cents / 100m).ToString("N2",culture);
        var from = new DateTimePicker { Format = DateTimePickerFormat.Short, ShowCheckBox = true, Checked = false, Width = 145 };
        var until = new DateTimePicker { Format = DateTimePickerFormat.Short, ShowCheckBox = true, Checked = false, Width = 145,
            MaxDate = new DateTime(9998,12,31) };
        var refresh = new Button { Text = "Prikaži", AutoSize = true };
        var filters = new FlowLayoutPanel { Dock = DockStyle.Fill, WrapContents = true, AutoScroll = true };
        filters.Controls.Add(new Label { Text = "Nastanek od (UTC)", AutoSize = true });
        filters.Controls.Add(from);
        filters.Controls.Add(new Label { Text = "Do vključno (UTC)", AutoSize = true });
        filters.Controls.Add(until);
        filters.Controls.Add(refresh);
        var detail = new Button { Text = "Odpri temeljnico", AutoSize = true };
        filters.Controls.Add(detail);
        var grid = new DataGridView { Dock = DockStyle.Fill, ReadOnly = true,
            AllowUserToAddRows = false, AllowUserToDeleteRows = false, RowHeadersVisible = false,
            AutoSizeColumnsMode = DataGridViewAutoSizeColumnsMode.Fill };
        foreach (var label in new[] {"Čas (UTC)","ID temeljnice","Opis","Postavke","Breme EUR","Dobro EUR"})
            grid.Columns.Add(label,label);
        foreach (DataGridViewColumn column in grid.Columns)
            column.SortMode = DataGridViewColumnSortMode.NotSortable;
        var status = new Label { Dock = DockStyle.Fill, AutoEllipsis = true, TextAlign = ContentAlignment.MiddleLeft };
        void Reload()
        {
            grid.Rows.Clear();
            status.Text = "";
            try
            {
                DateTimeOffset? start = from.Checked ? new DateTimeOffset(DateTime.SpecifyKind(from.Value.Date,DateTimeKind.Unspecified),TimeSpan.Zero) : null;
                DateTimeOffset? end = until.Checked ? new DateTimeOffset(DateTime.SpecifyKind(until.Value.Date.AddDays(1),DateTimeKind.Unspecified),TimeSpan.Zero) : null;
                var rows = load(start,end);
                if (IsDisposed || !Visible) return;
                long debit = 0, credit = 0;
                foreach (var row in rows)
                {
                    debit = checked(debit + row.DebitCents);
                    credit = checked(credit + row.CreditCents);
                    grid.Rows.Add(row.CreatedUtc,row.JournalId,row.Memo,row.LineCount,Euros(row.DebitCents),Euros(row.CreditCents));
                }
                status.Text = $"Temeljnice: {rows.Count}  |  Breme: {Euros(debit)} EUR  |  Dobro: {Euros(credit)} EUR";
            }
            catch (Exception)
            {
                if (IsDisposed || !Visible) return;
                grid.Rows.Clear();
                status.Text = "Pregled ni na voljo. Preveri interval, veljavnost seje ali omejitev števila zapisov.";
            }
        }
        detail.Click += (_,_) =>
        {
            if (grid.CurrentRow?.Cells[1].Value is string id)
            {
                SelectedJournalId = id;
                DialogResult = DialogResult.OK;
                Close();
            }
        };
        refresh.Click += (_,_) => Reload();
        Shown += (_,_) => Reload();
        var heading = new Label { Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft,
            Text = "Potrjene sintetične temeljnice · čas nastanka, ne računovodski datum · samo pregled" };
        var close = new Button { Text = "Zapri", Dock = DockStyle.Right, Width = 100, DialogResult = DialogResult.OK };
        var bottom = new Panel { Dock = DockStyle.Fill };
        bottom.Controls.Add(status);
        bottom.Controls.Add(close);
        var layout = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 4, Padding = new Padding(16) };
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute,42));
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute,64));
        layout.RowStyles.Add(new RowStyle(SizeType.Percent,100));
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute,48));
        layout.Controls.Add(heading,0,0);
        layout.Controls.Add(filters,0,1);
        layout.Controls.Add(grid,0,2);
        layout.Controls.Add(bottom,0,3);
        Controls.Add(layout);
        CancelButton = close;
        FormClosed += (_,_) => { grid.Rows.Clear(); status.Text = ""; };
    }
}
