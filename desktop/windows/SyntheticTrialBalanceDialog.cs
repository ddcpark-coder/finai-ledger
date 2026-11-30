using System;
using System.Drawing;
using System.Globalization;
using System.Windows.Forms;

namespace EIntegrator.Desktop;

internal sealed class SyntheticTrialBalanceDialog : Form
{
    internal string? SelectedAccount { get; private set; }

    internal SyntheticTrialBalanceDialog(EncryptedLedgerStore.TrialBalance balance)
    {
        Text = "FinAI – bruto bilanca (sintetični podatki)";
        StartPosition = FormStartPosition.CenterParent;
        Size = new Size(860, 620);
        MinimumSize = new Size(640, 420);
        BackColor = Color.FromArgb(8, 23, 36);
        ForeColor = Color.White;
        Font = new Font("Segoe UI", 10);
        var culture = CultureInfo.GetCultureInfo("sl-SI");
        string Euros(long cents) => (cents / 100m).ToString("N2", culture) + " EUR";
        var heading = new Label
        {
            Dock = DockStyle.Fill, AutoEllipsis = true,
            TextAlign = ContentAlignment.MiddleLeft,
            Text = "Vse potrjene sintetične knjižbe · brez omejitve obdobja · samo pregled"
        };
        var grid = new DataGridView
        {
            Dock = DockStyle.Fill, ReadOnly = true, AllowUserToAddRows = false,
            AllowUserToDeleteRows = false, AllowUserToOrderColumns = false,
            AutoSizeColumnsMode = DataGridViewAutoSizeColumnsMode.Fill,
            RowHeadersVisible = false, MultiSelect = false,
            SelectionMode = DataGridViewSelectionMode.FullRowSelect,
            BackgroundColor = Color.FromArgb(13, 32, 46)
        };
        foreach (var column in new[] {"Konto", "Breme", "Dobro", "Saldo (B − D)"})
            grid.Columns.Add(column, column);
        foreach (DataGridViewColumn column in grid.Columns)
            column.SortMode = DataGridViewColumnSortMode.NotSortable;
        foreach (var row in balance.Accounts)
            grid.Rows.Add(row.Account, Euros(row.DebitCents), Euros(row.CreditCents), Euros(row.NetCents));
        var totals = new Label
        {
            Dock = DockStyle.Fill, TextAlign = ContentAlignment.MiddleLeft,
            AutoEllipsis = true, ForeColor = Color.FromArgb(126, 222, 205),
            Text = $"Breme: {Euros(balance.DebitCents)}   Dobro: {Euros(balance.CreditCents)}   |   Uravnoteženo"
        };
        var close = new Button {Text = "Zapri", Dock = DockStyle.Right, Width = 120, DialogResult = DialogResult.OK};
        var bottom = new Panel { Dock = DockStyle.Fill };
        bottom.Controls.Add(totals);
        bottom.Controls.Add(close);
        var openCard = new Button { Text = "Kartica konta", Dock = DockStyle.Right, Width = 140 };
        openCard.Click += (_, _) =>
        {
            if (grid.CurrentRow?.Cells[0].Value is string account)
            {
                SelectedAccount = account;
                DialogResult = DialogResult.OK;
                Close();
            }
        };
        bottom.Controls.Add(openCard);
        var layout = new TableLayoutPanel {Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 3, Padding = new Padding(16)};
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute, 48));
        layout.RowStyles.Add(new RowStyle(SizeType.Percent, 100));
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute, 48));
        layout.Controls.Add(heading,0,0);
        layout.Controls.Add(grid,0,1);
        layout.Controls.Add(bottom,0,2);
        Controls.Add(layout);
        CancelButton = close;
        FormClosed += (_, _) => grid.Rows.Clear();
    }
}
