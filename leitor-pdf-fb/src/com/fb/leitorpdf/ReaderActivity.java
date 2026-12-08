package com.fb.leitorpdf;

import android.app.Activity;
import android.app.AlertDialog;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.UriPermission;
import android.database.Cursor;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.graphics.pdf.PdfRenderer;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.ParcelFileDescriptor;
import android.provider.OpenableColumns;
import android.text.InputType;
import android.text.TextUtils;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.view.Window;
import android.view.WindowInsets;
import android.view.WindowInsetsController;
import android.view.WindowManager;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.ImageButton;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.SeekBar;
import android.widget.TextView;
import android.widget.Toast;

import java.io.File;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.OutputStream;

public class ReaderActivity extends Activity implements PdfView.Listener {

    private PdfView pdf;
    private LinearLayout topBar, bottomBar;
    private TextView title, pageLabel;
    private SeekBar seek;
    private ProgressBar progress;
    private ImageButton nightBtn;
    private boolean barsVisible = true;
    private boolean seeking;
    private Uri uri;
    private String name = "PDF";
    private SharedPreferences prefs;
    private boolean loaded;
    private int sysTop, sysBottom, sysLeft, sysRight;

    private int dp(float v) {
        return (int) TypedValue.applyDimension(TypedValue.COMPLEX_UNIT_DIP, v, getResources().getDisplayMetrics());
    }

    @Override
    protected void onCreate(Bundle b) {
        super.onCreate(b);
        prefs = Recents.prefs(this);
        Window win = getWindow();
        win.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        if (Build.VERSION.SDK_INT >= 30) {
            win.setDecorFitsSystemWindows(false);
        } else {
            win.getDecorView().setSystemUiVisibility(View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                    | View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN | View.SYSTEM_UI_FLAG_LAYOUT_HIDE_NAVIGATION);
        }
        if (Build.VERSION.SDK_INT >= 28) {
            win.getAttributes().layoutInDisplayCutoutMode =
                    WindowManager.LayoutParams.LAYOUT_IN_DISPLAY_CUTOUT_MODE_SHORT_EDGES;
        }

        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(0xFF2B2B2B);

        pdf = new PdfView(this);
        pdf.setListener(this);
        root.addView(pdf, new FrameLayout.LayoutParams(-1, -1));

        // ---- top bar
        topBar = new LinearLayout(this);
        topBar.setOrientation(LinearLayout.HORIZONTAL);
        topBar.setGravity(Gravity.CENTER_VERTICAL);
        topBar.setBackgroundColor(0xEE1A1A1A);
        ImageButton back = iconButton(R.drawable.ic_back, "Voltar");
        back.setOnClickListener(v -> finish());
        topBar.addView(back);
        title = new TextView(this);
        title.setTextColor(Color.WHITE);
        title.setTextSize(17);
        title.setSingleLine(true);
        title.setEllipsize(TextUtils.TruncateAt.MIDDLE);
        topBar.addView(title, new LinearLayout.LayoutParams(0, -2, 1f));
        nightBtn = iconButton(R.drawable.ic_moon, "Modo noturno");
        nightBtn.setOnClickListener(v -> setNight(!prefs.getBoolean("night", false)));
        topBar.addView(nightBtn);
        ImageButton share = iconButton(R.drawable.ic_share, "Compartilhar");
        share.setOnClickListener(v -> share());
        topBar.addView(share);
        topBar.setClickable(true);
        root.addView(topBar, new FrameLayout.LayoutParams(-1, -2, Gravity.TOP));

        // ---- bottom bar
        bottomBar = new LinearLayout(this);
        bottomBar.setOrientation(LinearLayout.HORIZONTAL);
        bottomBar.setGravity(Gravity.CENTER_VERTICAL);
        bottomBar.setBackgroundColor(0xEE1A1A1A);
        seek = new SeekBar(this);
        seek.setOnSeekBarChangeListener(new SeekBar.OnSeekBarChangeListener() {
            @Override
            public void onProgressChanged(SeekBar s, int p, boolean fromUser) {
                if (fromUser) {
                    pdf.goToPage(p);
                    updateLabel(p, pdf.getPageCount());
                }
            }

            @Override
            public void onStartTrackingTouch(SeekBar s) {
                seeking = true;
            }

            @Override
            public void onStopTrackingTouch(SeekBar s) {
                seeking = false;
            }
        });
        bottomBar.addView(seek, new LinearLayout.LayoutParams(0, dp(48), 1f));
        pageLabel = new TextView(this);
        pageLabel.setTextColor(Color.WHITE);
        pageLabel.setTextSize(15);
        pageLabel.setTypeface(Typeface.DEFAULT_BOLD);
        pageLabel.setGravity(Gravity.CENTER);
        pageLabel.setPadding(dp(14), dp(8), dp(14), dp(8));
        GradientDrawable pill = new GradientDrawable();
        pill.setColor(0xFF3A3A3A);
        pill.setCornerRadius(dp(20));
        pageLabel.setBackground(pill);
        pageLabel.setOnClickListener(v -> askPage());
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(-2, -2);
        lp.setMargins(dp(4), 0, dp(12), 0);
        bottomBar.addView(pageLabel, lp);
        bottomBar.setClickable(true);
        root.addView(bottomBar, new FrameLayout.LayoutParams(-1, -2, Gravity.BOTTOM));

        progress = new ProgressBar(this);
        root.addView(progress, new FrameLayout.LayoutParams(dp(48), dp(48), Gravity.CENTER));

        root.setOnApplyWindowInsetsListener((v, ins) -> {
            if (Build.VERSION.SDK_INT >= 30) {
                android.graphics.Insets i = ins.getInsetsIgnoringVisibility(
                        WindowInsets.Type.systemBars() | WindowInsets.Type.displayCutout());
                sysTop = i.top;
                sysBottom = i.bottom;
                sysLeft = i.left;
                sysRight = i.right;
            } else {
                sysTop = Math.max(sysTop, ins.getSystemWindowInsetTop());
                sysBottom = Math.max(sysBottom, ins.getSystemWindowInsetBottom());
                sysLeft = ins.getSystemWindowInsetLeft();
                sysRight = ins.getSystemWindowInsetRight();
            }
            applyInsets();
            return ins;
        });

        setContentView(root);
        setNight(prefs.getBoolean("night", false));
        pageLabel.setText("…");

        uri = getIntent() != null ? getIntent().getData() : null;
        if (uri == null) {
            Toast.makeText(this, "Nenhum arquivo para abrir", Toast.LENGTH_LONG).show();
            finish();
            return;
        }
        name = queryName(uri);
        title.setText(name);
        openDocument(null);
    }

    private void applyInsets() {
        topBar.setPadding(sysLeft + dp(4), sysTop + dp(4), sysRight + dp(4), dp(4));
        bottomBar.setPadding(sysLeft + dp(8), dp(6), sysRight, sysBottom + dp(6));
        pdf.setContentInsets(sysTop + dp(64), sysBottom + dp(72));
    }

    private ImageButton iconButton(int res, String desc) {
        ImageButton b = new ImageButton(this);
        b.setImageResource(res);
        b.setContentDescription(desc);
        TypedValue tv = new TypedValue();
        getTheme().resolveAttribute(android.R.attr.selectableItemBackgroundBorderless, tv, true);
        b.setBackgroundResource(tv.resourceId);
        b.setLayoutParams(new LinearLayout.LayoutParams(dp(48), dp(48)));
        return b;
    }

    // ---------------------------------------------------------------- open

    private String queryName(Uri u) {
        String n = null;
        try (Cursor c = getContentResolver().query(u, new String[]{OpenableColumns.DISPLAY_NAME}, null, null, null)) {
            if (c != null && c.moveToFirst()) n = c.getString(0);
        } catch (Exception ignored) {
        }
        if (n == null) n = u.getLastPathSegment();
        return n == null ? "PDF" : n;
    }

    private void openDocument(final String password) {
        progress.setVisibility(View.VISIBLE);
        new Thread(() -> {
            PdfRenderer r = null;
            String error = null;
            boolean needPassword = false;
            try {
                r = openRenderer(password, false);
            } catch (SecurityException se) {
                needPassword = true;
            } catch (Throwable first) {
                try {
                    r = openRenderer(password, true);
                } catch (SecurityException se) {
                    needPassword = true;
                } catch (Throwable t) {
                    error = t.getMessage();
                }
            }
            final PdfRenderer fr = r;
            final String fe = error;
            final boolean fpw = needPassword;
            runOnUiThread(() -> {
                progress.setVisibility(View.GONE);
                if (isFinishing() || isDestroyed()) {
                    if (fr != null) fr.close();
                    return;
                }
                if (fr != null) {
                    onOpened(fr);
                } else if (fpw) {
                    askPassword(password != null);
                } else {
                    new AlertDialog.Builder(this)
                            .setTitle("Não foi possível abrir")
                            .setMessage("O arquivo pode estar corrompido ou não é um PDF válido."
                                    + (fe != null ? "\n\n" + fe : ""))
                            .setPositiveButton("OK", (d, w) -> finish())
                            .setOnCancelListener(d -> finish())
                            .show();
                }
            });
        }).start();
    }

    private PdfRenderer openRenderer(String password, boolean viaCopy) throws Exception {
        ParcelFileDescriptor pfd;
        if (viaCopy) {
            File f = new File(getCacheDir(), "aberto.pdf");
            try (InputStream in = getContentResolver().openInputStream(uri);
                 OutputStream out = new FileOutputStream(f)) {
                if (in == null) throw new java.io.IOException("Sem acesso ao arquivo");
                byte[] buf = new byte[64 * 1024];
                int n;
                while ((n = in.read(buf)) > 0) out.write(buf, 0, n);
            }
            pfd = ParcelFileDescriptor.open(f, ParcelFileDescriptor.MODE_READ_ONLY);
        } else {
            try {
                pfd = getContentResolver().openFileDescriptor(uri, "r");
            } catch (SecurityException noPermission) {
                // not a password problem: surface as generic error
                throw new java.io.IOException("Sem permissão para ler o arquivo");
            }
            if (pfd == null) throw new java.io.IOException("Arquivo indisponível");
        }
        try {
            if (password != null && Build.VERSION.SDK_INT >= 35) {
                try {
                    return new PdfRenderer(pfd, new android.graphics.pdf.LoadParams.Builder()
                            .setPassword(password).build());
                } catch (NoSuchMethodError | NoClassDefFoundError e) {
                    throw new java.io.IOException("Este Android não suporta PDFs com senha");
                }
            }
            return new PdfRenderer(pfd);
        } catch (Throwable t) {
            try {
                pfd.close();
            } catch (Exception ignored) {
            }
            throw t;
        }
    }

    private void onOpened(PdfRenderer r) {
        loaded = true;
        float pos = prefs.getFloat("pos_" + uri, 0f);
        pdf.setDocument(r, pos);
        rememberRecent();
    }

    private void rememberRecent() {
        boolean persisted = false;
        try {
            getContentResolver().takePersistableUriPermission(uri, Intent.FLAG_GRANT_READ_URI_PERMISSION);
        } catch (Exception ignored) {
        }
        try {
            for (UriPermission p : getContentResolver().getPersistedUriPermissions()) {
                if (p.getUri().equals(uri) && p.isReadPermission()) persisted = true;
            }
        } catch (Exception ignored) {
        }
        if (persisted || "file".equals(uri.getScheme())) Recents.add(this, uri.toString(), name);
    }

    private void askPassword(boolean wrong) {
        if (Build.VERSION.SDK_INT < 35) {
            new AlertDialog.Builder(this)
                    .setTitle("PDF protegido")
                    .setMessage("Este PDF tem senha. Abrir PDFs com senha requer Android 15 ou superior.")
                    .setPositiveButton("OK", (d, w) -> finish())
                    .setOnCancelListener(d -> finish())
                    .show();
            return;
        }
        final EditText et = new EditText(this);
        et.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
        et.setHint("Senha");
        FrameLayout box = new FrameLayout(this);
        box.setPadding(dp(20), dp(8), dp(20), 0);
        box.addView(et);
        new AlertDialog.Builder(this)
                .setTitle(wrong ? "Senha incorreta" : "PDF protegido por senha")
                .setView(box)
                .setPositiveButton("Abrir", (d, w) -> openDocument(et.getText().toString()))
                .setNegativeButton("Cancelar", (d, w) -> finish())
                .setOnCancelListener(d -> finish())
                .show();
    }

    // ---------------------------------------------------------------- PdfView.Listener

    @Override
    public void onDocumentReady(int pageCount) {
        seek.setMax(Math.max(0, pageCount - 1));
        updateLabel(pdf.getCurrentPage(), pageCount);
    }

    @Override
    public void onPageChanged(int page, int count) {
        if (!seeking) seek.setProgress(page);
        updateLabel(page, count);
    }

    @Override
    public void onSingleTap() {
        setBarsVisible(!barsVisible);
    }

    private void updateLabel(int page, int count) {
        pageLabel.setText((page + 1) + " / " + count);
    }

    // ---------------------------------------------------------------- actions

    private void setBarsVisible(boolean show) {
        barsVisible = show;
        topBar.animate().alpha(show ? 1f : 0f).translationY(show ? 0 : -topBar.getHeight()).setDuration(180)
                .withStartAction(() -> { if (show) topBar.setVisibility(View.VISIBLE); })
                .withEndAction(() -> { if (!show) topBar.setVisibility(View.INVISIBLE); });
        bottomBar.animate().alpha(show ? 1f : 0f).translationY(show ? 0 : bottomBar.getHeight()).setDuration(180)
                .withStartAction(() -> { if (show) bottomBar.setVisibility(View.VISIBLE); })
                .withEndAction(() -> { if (!show) bottomBar.setVisibility(View.INVISIBLE); });
        if (Build.VERSION.SDK_INT >= 30) {
            WindowInsetsController c = getWindow().getInsetsController();
            if (c != null) {
                c.setSystemBarsBehavior(WindowInsetsController.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE);
                if (show) c.show(WindowInsets.Type.systemBars());
                else c.hide(WindowInsets.Type.systemBars());
            }
        }
    }

    private void setNight(boolean on) {
        prefs.edit().putBoolean("night", on).apply();
        pdf.setNight(on);
        nightBtn.setColorFilter(on ? 0xFFFFC107 : Color.WHITE);
    }

    private void askPage() {
        final int count = pdf.getPageCount();
        if (count == 0) return;
        final EditText et = new EditText(this);
        et.setInputType(InputType.TYPE_CLASS_NUMBER);
        et.setHint("1 – " + count);
        FrameLayout box = new FrameLayout(this);
        box.setPadding(dp(20), dp(8), dp(20), 0);
        box.addView(et);
        AlertDialog d = new AlertDialog.Builder(this)
                .setTitle("Ir para a página")
                .setView(box)
                .setPositiveButton("Ir", (dlg, w) -> {
                    try {
                        int p = Integer.parseInt(et.getText().toString().trim()) - 1;
                        pdf.goToPage(Math.max(0, Math.min(count - 1, p)));
                    } catch (NumberFormatException ignored) {
                    }
                })
                .setNegativeButton("Cancelar", null)
                .create();
        d.getWindow().setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_STATE_VISIBLE);
        d.show();
        et.requestFocus();
    }

    private void share() {
        Intent s = new Intent(Intent.ACTION_SEND);
        s.setType("application/pdf");
        s.putExtra(Intent.EXTRA_STREAM, uri);
        s.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
        try {
            startActivity(Intent.createChooser(s, "Compartilhar PDF"));
        } catch (Exception e) {
            Toast.makeText(this, "Não foi possível compartilhar", Toast.LENGTH_SHORT).show();
        }
    }

    // ---------------------------------------------------------------- lifecycle

    @Override
    protected void onPause() {
        super.onPause();
        if (loaded && pdf.getPageCount() > 0) {
            prefs.edit().putFloat("pos_" + uri, pdf.getPosition()).apply();
        }
    }

    @Override
    protected void onDestroy() {
        super.onDestroy();
        if (pdf != null) pdf.closeDocument();
    }
}
