package com.fb.leitorpdf;

import android.app.Activity;
import android.app.AlertDialog;
import android.content.Intent;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.Bundle;
import android.text.format.DateUtils;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.widget.BaseAdapter;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.ListView;
import android.widget.TextView;
import android.widget.Toast;

import java.util.ArrayList;
import java.util.List;

public class MainActivity extends Activity {

    private static final int REQ_OPEN = 1;
    private List<Recents.Item> items = new ArrayList<>();
    private RecentAdapter adapter;
    private TextView empty;

    private int dp(float v) {
        return (int) TypedValue.applyDimension(TypedValue.COMPLEX_UNIT_DIP, v, getResources().getDisplayMetrics());
    }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);

        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(0xFF121212);
        root.setPadding(dp(20), dp(20), dp(20), 0);
        root.setOnApplyWindowInsetsListener((v, ins) -> {
            v.setPadding(dp(20) + ins.getSystemWindowInsetLeft(), dp(20) + ins.getSystemWindowInsetTop(),
                    dp(20) + ins.getSystemWindowInsetRight(), ins.getSystemWindowInsetBottom());
            return ins;
        });

        TextView title = new TextView(this);
        title.setText(R.string.app_name);
        title.setTextColor(Color.WHITE);
        title.setTextSize(28);
        title.setTypeface(Typeface.DEFAULT_BOLD);
        root.addView(title);

        TextView sub = new TextView(this);
        sub.setText("Sem anúncios. Sem internet. Só os seus PDFs.");
        sub.setTextColor(0xFF9E9E9E);
        sub.setTextSize(14);
        sub.setPadding(0, dp(4), 0, dp(20));
        root.addView(sub);

        LinearLayout open = new LinearLayout(this);
        open.setOrientation(LinearLayout.HORIZONTAL);
        open.setGravity(Gravity.CENTER);
        GradientDrawable bg = new GradientDrawable();
        bg.setColor(0xFFE53935);
        bg.setCornerRadius(dp(16));
        open.setBackground(bg);
        open.setPadding(dp(16), dp(18), dp(16), dp(18));
        ImageView ic = new ImageView(this);
        ic.setImageResource(R.drawable.ic_pdf);
        open.addView(ic, new LinearLayout.LayoutParams(dp(26), dp(26)));
        TextView openTxt = new TextView(this);
        openTxt.setText("Abrir PDF");
        openTxt.setTextColor(Color.WHITE);
        openTxt.setTextSize(18);
        openTxt.setTypeface(Typeface.DEFAULT_BOLD);
        openTxt.setPadding(dp(12), 0, 0, 0);
        open.addView(openTxt);
        open.setClickable(true);
        open.setFocusable(true);
        open.setOnClickListener(v -> pickFile());
        root.addView(open, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT));

        TextView recentLabel = new TextView(this);
        recentLabel.setText("Recentes");
        recentLabel.setTextColor(0xFFBDBDBD);
        recentLabel.setTextSize(15);
        recentLabel.setTypeface(Typeface.DEFAULT_BOLD);
        recentLabel.setPadding(0, dp(28), 0, dp(8));
        root.addView(recentLabel);

        empty = new TextView(this);
        empty.setText("Nenhum PDF aberto ainda.\nToque em \"Abrir PDF\" ou abra um PDF a partir de outro app.");
        empty.setTextColor(0xFF757575);
        empty.setTextSize(14);
        empty.setPadding(0, dp(12), 0, 0);
        root.addView(empty);

        ListView list = new ListView(this);
        list.setDivider(null);
        list.setClipToPadding(false);
        adapter = new RecentAdapter();
        list.setAdapter(adapter);
        list.setOnItemClickListener((p, v, pos, id) -> openUri(Uri.parse(items.get(pos).uri)));
        list.setOnItemLongClickListener((p, v, pos, id) -> {
            final Recents.Item it = items.get(pos);
            new AlertDialog.Builder(this)
                    .setTitle(it.name)
                    .setMessage("Remover da lista de recentes?")
                    .setPositiveButton("Remover", (d, w) -> {
                        try {
                            getContentResolver().releasePersistableUriPermission(Uri.parse(it.uri),
                                    Intent.FLAG_GRANT_READ_URI_PERMISSION);
                        } catch (Exception ignored) {
                        }
                        Recents.remove(this, it.uri);
                        refresh();
                    })
                    .setNegativeButton("Cancelar", null)
                    .show();
            return true;
        });
        root.addView(list, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f));

        setContentView(root);
    }

    @Override
    protected void onResume() {
        super.onResume();
        refresh();
    }

    private void refresh() {
        items = Recents.load(this);
        adapter.notifyDataSetChanged();
        empty.setVisibility(items.isEmpty() ? View.VISIBLE : View.GONE);
    }

    private void pickFile() {
        Intent i = new Intent(Intent.ACTION_OPEN_DOCUMENT);
        i.addCategory(Intent.CATEGORY_OPENABLE);
        i.setType("application/pdf");
        try {
            startActivityForResult(i, REQ_OPEN);
        } catch (Exception e) {
            Toast.makeText(this, "Não foi possível abrir o seletor de arquivos", Toast.LENGTH_LONG).show();
        }
    }

    @Override
    protected void onActivityResult(int req, int res, Intent data) {
        super.onActivityResult(req, res, data);
        if (req == REQ_OPEN && res == RESULT_OK && data != null && data.getData() != null) {
            Uri uri = data.getData();
            try {
                getContentResolver().takePersistableUriPermission(uri, Intent.FLAG_GRANT_READ_URI_PERMISSION);
            } catch (Exception ignored) {
            }
            openUri(uri);
        }
    }

    private void openUri(Uri uri) {
        Intent i = new Intent(this, ReaderActivity.class);
        i.setData(uri);
        i.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        startActivity(i);
    }

    private class RecentAdapter extends BaseAdapter {
        @Override
        public int getCount() {
            return items.size();
        }

        @Override
        public Object getItem(int p) {
            return items.get(p);
        }

        @Override
        public long getItemId(int p) {
            return p;
        }

        @Override
        public View getView(int p, View convert, ViewGroup parent) {
            LinearLayout row;
            TextView name, when;
            if (convert == null) {
                row = new LinearLayout(MainActivity.this);
                row.setOrientation(LinearLayout.HORIZONTAL);
                row.setGravity(Gravity.CENTER_VERTICAL);
                row.setPadding(dp(4), dp(12), dp(4), dp(12));
                ImageView ic = new ImageView(MainActivity.this);
                ic.setImageResource(R.drawable.ic_pdf);
                ic.setColorFilter(0xFFE53935);
                row.addView(ic, new LinearLayout.LayoutParams(dp(30), dp(30)));
                LinearLayout col = new LinearLayout(MainActivity.this);
                col.setOrientation(LinearLayout.VERTICAL);
                col.setPadding(dp(14), 0, 0, 0);
                name = new TextView(MainActivity.this);
                name.setTextColor(Color.WHITE);
                name.setTextSize(16);
                name.setSingleLine(true);
                name.setEllipsize(android.text.TextUtils.TruncateAt.MIDDLE);
                when = new TextView(MainActivity.this);
                when.setTextColor(0xFF8A8A8A);
                when.setTextSize(13);
                col.addView(name);
                col.addView(when);
                row.addView(col, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f));
                row.setTag(new TextView[]{name, when});
            } else {
                row = (LinearLayout) convert;
            }
            TextView[] tv = (TextView[]) row.getTag();
            Recents.Item it = items.get(p);
            tv[0].setText(it.name);
            float pos = Recents.prefs(MainActivity.this).getFloat("pos_" + it.uri, -1f);
            String page = pos >= 0 ? "Página " + ((int) pos + 1) + " · " : "";
            tv[1].setText(page + DateUtils.getRelativeTimeSpanString(it.time));
            return row;
        }
    }
}
