using System;
using System.Drawing;
using System.Globalization;
using System.Windows.Forms;

namespace EIntegrator.Desktop;

internal sealed class SyntheticAccountCardDialog : Form
{
    internal SyntheticAccountCardDialog(EncryptedLedgerStore.AccountCard card)
    {
        Text = "FinAI – kartica konta " + card.Account + " (sintetično)";
        StartPosition = FormStartPosition.CenterParent;
        Size = new Size(1080, 620);
        MinimumSize = new Size(780, 420);
        BackColor = Color.FromArgb(8,23,36);
        ForeColor = Color.White;
        Font = new Font("Segoe UI",10);
        var culture = CultureInfo.GetCultureInfo("sl-SI");
        string Euros(long cents) => (cents / 100m).ToString("N2",culture);
        var heading = new Label { Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft,
            Text = "Konto " + card.Account + " · vse potrjene sintetične knjižbe · EUR · samo pregled" };
        var grid = new DataGridView { Dock = DockStyle.Fill, ReadOnly = true,
            AllowUserToAddRows = false, AllowUserToDeleteRows = false,
            RowHeadersVisible = false, MultiSelect = false,
            AutoSizeColumnsMode = DataGridViewAutoSizeColumnsMode.Fill };
        foreach (var label in new[] {"Čas (UTC)","Opis","Breme","Dobro","Tekoči saldo"})
            grid.Columns.Add(label,label);
        foreach (DataGridViewColumn column in grid.Columns)
            column.SortMode = DataGridViewColumnSortMode.NotSortable;
        foreach (var row in card.Lines)
            grid.Rows.Add(row.CreatedUtc,row.Memo,Euros(row.DebitCents),
                Euros(row.CreditCents),Euros(row.RunningBalanceCents));
        var totals = new Label { Dock = DockStyle.Fill, AutoEllipsis = true,
            TextAlign = ContentAlignment.MiddleLeft,
            Text = $"Breme: {Euros(card.DebitCents)}   Dobro: {Euros(card.CreditCents)}   Saldo: {Euros(card.BalanceCents)} EUR" };
        var close = new Button { Text = "Zapri", Dock = DockStyle.Right, Width = 100, DialogResult = DialogResult.OK };
        var bottom = new Panel { Dock = DockStyle.Fill };
        bottom.Controls.Add(totals);
        bottom.Controls.Add(close);
        var layout = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 3, Padding = new Padding(16) };
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute,48));
        layout.RowStyles.Add(new RowStyle(SizeType.Percent,100));
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute,48));
        layout.Controls.Add(heading,0,0);
        layout.Controls.Add(grid,0,1);
        layout.Controls.Add(bottom,0,2);
        Controls.Add(layout);
        CancelButton = close;
        FormClosed += (_, _) => grid.Rows.Clear();
    }
}
