package com.fb.leitorpdf;

import android.animation.ValueAnimator;
import android.content.Context;
import android.graphics.Bitmap;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.ColorMatrix;
import android.graphics.ColorMatrixColorFilter;
import android.graphics.Matrix;
import android.graphics.Paint;
import android.graphics.RectF;
import android.graphics.pdf.PdfRenderer;
import android.os.Handler;
import android.os.Looper;
import android.util.LruCache;
import android.view.GestureDetector;
import android.view.MotionEvent;
import android.view.ScaleGestureDetector;
import android.view.View;
import android.view.animation.DecelerateInterpolator;
import android.widget.OverScroller;

import java.util.ArrayList;
import java.util.HashSet;
import java.util.List;
import java.util.Set;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Continuous vertical PDF view with pinch zoom, double-tap zoom, fling and
 * sharp re-rendering of the visible area when zoomed in.
 * All PdfRenderer access happens on a single background thread.
 */
public class PdfView extends View {

    public interface Listener {
        void onDocumentReady(int pageCount);
        void onPageChanged(int page, int count);
        void onSingleTap();
    }

    private static final float MAX_ZOOM = 8f;
    private static final int MAX_BITMAP_SIDE = 8192;

    private PdfRenderer renderer;
    private ExecutorService exec;
    private final Handler main = new Handler(Looper.getMainLooper());
    private Listener listener;

    private int count;
    private float[] pw, ph;           // page size in points
    private float[] baseTop, baseH;   // layout at zoom 1, in px
    private float totalH;
    private int laidOutWidth;
    private final float gap;
    private int insetTop, insetBottom;

    private float zoom = 1f;
    private float sx, sy;

    private boolean night;
    private final Paint bmpPaint = new Paint(Paint.FILTER_BITMAP_FLAG);
    private final Paint pagePaint = new Paint();

    private final LruCache<Integer, Bitmap> cache;
    private final Set<Integer> pending = new HashSet<>();
    private int renderWidth;
    private volatile int generation;
    private volatile int visFirst, visLast;

    private static class Tile {
        Bitmap bmp;
        RectF content;
    }

    private List<Tile> tiles = new ArrayList<>();
    private float tileZoom = -1f;
    private volatile int tileGen;
    private final Runnable detailTask = this::renderDetail;

    private final OverScroller scroller;
    private final GestureDetector gestures;
    private final ScaleGestureDetector scaleGestures;
    private ValueAnimator zoomAnim;
    private int lastReportedPage = -1;
    private float pendingPosition = -1f;

    public PdfView(Context ctx) {
        super(ctx);
        gap = 8 * ctx.getResources().getDisplayMetrics().density;
        scroller = new OverScroller(ctx);
        cache = new LruCache<Integer, Bitmap>(160 * 1024 * 1024) {
            @Override
            protected int sizeOf(Integer key, Bitmap value) {
                return value.getAllocationByteCount();
            }
        };
        gestures = new GestureDetector(ctx, new GestureDetector.SimpleOnGestureListener() {
            @Override
            public boolean onDown(MotionEvent e) {
                scroller.forceFinished(true);
                if (zoomAnim != null) zoomAnim.cancel();
                return true;
            }

            @Override
            public boolean onScroll(MotionEvent e1, MotionEvent e2, float dx, float dy) {
                if (scaleGestures.isInProgress()) return false;
                sx += dx;
                sy += dy;
                changed();
                return true;
            }

            @Override
            public boolean onFling(MotionEvent e1, MotionEvent e2, float vx, float vy) {
                if (scaleGestures.isInProgress()) return false;
                scroller.fling((int) sx, (int) sy, (int) -vx, (int) -vy,
                        0, (int) maxX(), 0, (int) maxY());
                postInvalidateOnAnimation();
                return true;
            }

            @Override
            public boolean onSingleTapConfirmed(MotionEvent e) {
                if (listener != null) listener.onSingleTap();
                return true;
            }

            @Override
            public boolean onDoubleTap(MotionEvent e) {
                animateZoom(zoom > 1.5f ? 1f : 2.5f, e.getX(), e.getY());
                return true;
            }
        });
        scaleGestures = new ScaleGestureDetector(ctx, new ScaleGestureDetector.SimpleOnScaleGestureListener() {
            @Override
            public boolean onScale(ScaleGestureDetector d) {
                zoomAround(zoom * d.getScaleFactor(), d.getFocusX(), d.getFocusY());
                return true;
            }

            @Override
            public void onScaleEnd(ScaleGestureDetector d) {
                scheduleDetail();
            }
        });
        scaleGestures.setQuickScaleEnabled(true);
    }

    public void setListener(Listener l) {
        listener = l;
    }

    // ---------------------------------------------------------------- document

    public void setDocument(final PdfRenderer r, float startPosition) {
        closeDocument();
        exec = Executors.newSingleThreadExecutor();
        renderer = r;
        final int gen = ++generation;
        exec.execute(() -> {
            int n = r.getPageCount();
            float[] w = new float[n], h = new float[n];
            for (int i = 0; i < n; i++) {
                try (PdfRenderer.Page p = r.openPage(i)) {
                    w[i] = Math.max(1, p.getWidth());
                    h[i] = Math.max(1, p.getHeight());
                } catch (Throwable t) {
                    w[i] = 612;
                    h[i] = 792;
                }
            }
            main.post(() -> {
                if (gen != generation) return;
                pw = w;
                ph = h;
                count = n;
                zoom = 1f;
                sx = sy = 0;
                pendingPosition = startPosition;
                laidOutWidth = 0;
                layoutPages();
                if (listener != null) listener.onDocumentReady(n);
                invalidate();
            });
        });
    }

    public void closeDocument() {
        generation++;
        tileGen++;
        main.removeCallbacks(detailTask);
        cache.evictAll();
        pending.clear();
        tiles = new ArrayList<>();
        count = 0;
        lastReportedPage = -1;
        if (exec != null) {
            final PdfRenderer r = renderer;
            exec.execute(() -> {
                try {
                    if (r != null) r.close();
                } catch (Throwable ignored) {
                }
            });
            exec.shutdown();
            exec = null;
        }
        renderer = null;
    }

    public int getPageCount() {
        return count;
    }

    public void setNight(boolean on) {
        night = on;
        if (on) {
            ColorMatrix cm = new ColorMatrix(new float[]{
                    -1, 0, 0, 0, 255,
                    0, -1, 0, 0, 255,
                    0, 0, -1, 0, 255,
                    0, 0, 0, 1, 0});
            bmpPaint.setColorFilter(new ColorMatrixColorFilter(cm));
        } else {
            bmpPaint.setColorFilter(null);
        }
        invalidate();
    }

    public void setContentInsets(int top, int bottom) {
        if (top == insetTop && bottom == insetBottom) return;
        float pos = laidOutWidth > 0 ? getPosition() : pendingPosition;
        insetTop = top;
        insetBottom = bottom;
        if (laidOutWidth > 0) {
            layoutPages();
            setPosition(pos);
        }
    }

    // ---------------------------------------------------------------- layout

    @Override
    protected void onSizeChanged(int w, int h, int ow, int oh) {
        super.onSizeChanged(w, h, ow, oh);
        if (count == 0) return;
        if (laidOutWidth > 0 && w != laidOutWidth) {
            float pos = getPosition();
            zoom = 1f;
            sx = 0;
            layoutPages();
            setPosition(pos);
        } else {
            layoutPages();
        }
    }

    private void layoutPages() {
        int w = getWidth();
        if (w == 0 || count == 0) return;
        if (w != laidOutWidth) {
            cache.evictAll();
            pending.clear();
            tiles = new ArrayList<>();
            tileZoom = -1;
            generation++;
            renderWidth = Math.min(w, 2048);
        }
        baseTop = new float[count];
        baseH = new float[count];
        float y = insetTop;
        for (int i = 0; i < count; i++) {
            baseTop[i] = y;
            baseH[i] = ph[i] * w / pw[i];
            y += baseH[i] + gap;
        }
        totalH = y - gap + insetBottom;
        laidOutWidth = w;
        if (pendingPosition >= 0) {
            float p = pendingPosition;
            pendingPosition = -1;
            setPosition(p);
        } else {
            changed();
        }
    }

    private float maxX() {
        return Math.max(0, getWidth() * zoom - getWidth());
    }

    private float maxY() {
        return Math.max(0, totalH * zoom - getHeight());
    }

    private void clamp() {
        sx = Math.max(0, Math.min(sx, maxX()));
        sy = Math.max(0, Math.min(sy, maxY()));
    }

    private int pageAt(float yBase) {
        if (count == 0) return 0;
        int lo = 0, hi = count - 1;
        while (lo < hi) {
            int mid = (lo + hi + 1) >>> 1;
            if (baseTop[mid] <= yBase) lo = mid;
            else hi = mid - 1;
        }
        return lo;
    }

    /** Position as page index + fraction through that page (top of the visible area). */
    public float getPosition() {
        if (count == 0 || baseTop == null) return Math.max(0, pendingPosition);
        float yb = sy / zoom + insetTop;
        int i = pageAt(yb);
        float frac = (yb - baseTop[i]) / baseH[i];
        return i + Math.max(0, Math.min(0.999f, frac));
    }

    public void setPosition(float pos) {
        if (count == 0 || baseTop == null) {
            pendingPosition = pos;
            return;
        }
        int i = Math.max(0, Math.min(count - 1, (int) pos));
        float frac = Math.max(0, pos - (int) pos);
        float yb = baseTop[i] + frac * baseH[i];
        sy = (yb - insetTop) * zoom;
        changed();
    }

    public void goToPage(int page) {
        scroller.forceFinished(true);
        setPosition(page);
    }

    public int getCurrentPage() {
        return lastReportedPage < 0 ? 0 : lastReportedPage;
    }

    // ---------------------------------------------------------------- gestures

    @Override
    public boolean onTouchEvent(MotionEvent e) {
        scaleGestures.onTouchEvent(e);
        gestures.onTouchEvent(e);
        if (e.getActionMasked() == MotionEvent.ACTION_UP || e.getActionMasked() == MotionEvent.ACTION_CANCEL) {
            scheduleDetail();
        }
        return true;
    }

    private void zoomAround(float nz, float fx, float fy) {
        nz = Math.max(1f, Math.min(MAX_ZOOM, nz));
        sx = (sx + fx) * nz / zoom - fx;
        sy = (sy + fy) * nz / zoom - fy;
        zoom = nz;
        changed();
    }

    private void animateZoom(float target, final float fx, final float fy) {
        if (zoomAnim != null) zoomAnim.cancel();
        scroller.forceFinished(true);
        zoomAnim = ValueAnimator.ofFloat(zoom, target);
        zoomAnim.setDuration(220);
        zoomAnim.setInterpolator(new DecelerateInterpolator());
        zoomAnim.addUpdateListener(a -> zoomAround((Float) a.getAnimatedValue(), fx, fy));
        zoomAnim.start();
    }

    @Override
    public void computeScroll() {
        if (scroller.computeScrollOffset()) {
            sx = scroller.getCurrX();
            sy = scroller.getCurrY();
            changed();
        }
    }

    private void changed() {
        clamp();
        invalidate();
        if (count > 0 && baseTop != null) {
            visFirst = pageAt(sy / zoom);
            visLast = pageAt((sy + getHeight()) / zoom);
            int p = pageAt((sy + getHeight() / 2f) / zoom);
            if (p != lastReportedPage) {
                lastReportedPage = p;
                if (listener != null) listener.onPageChanged(p, count);
            }
        }
        scheduleDetail();
    }

    // ---------------------------------------------------------------- drawing

    @Override
    protected void onDraw(Canvas canvas) {
        canvas.drawColor(night ? 0xFF000000 : 0xFF2B2B2B);
        if (count == 0 || baseTop == null) return;
        int w = getWidth(), h = getHeight();
        int first = pageAt(sy / zoom);
        int last = pageAt((sy + h) / zoom);
        pagePaint.setColor(night ? 0xFF111111 : Color.WHITE);
        RectF dst = new RectF();
        for (int i = first; i <= last; i++) {
            float l = -sx, t = baseTop[i] * zoom - sy;
            dst.set(l, t, l + w * zoom, t + baseH[i] * zoom);
            canvas.drawRect(dst, pagePaint);
            Bitmap bm = cache.get(i);
            if (bm != null) canvas.drawBitmap(bm, null, dst, bmpPaint);
            else request(i);
        }
        if (tileZoom == zoom) {
            for (Tile t : tiles) {
                dst.set(t.content);
                dst.offset(-sx, -sy);
                canvas.drawBitmap(t.bmp, null, dst, bmpPaint);
            }
        }
        request(first - 1);
        request(last + 1);
        request(last + 2);
    }

    private void request(final int i) {
        if (i < 0 || i >= count || exec == null) return;
        if (pending.contains(i) || cache.get(i) != null) return;
        pending.add(i);
        final int gen = generation;
        final PdfRenderer r = renderer;
        float scale = renderWidth / pw[i];
        float bh = ph[i] * scale;
        float down = Math.min(1f, MAX_BITMAP_SIDE / Math.max(bh, renderWidth));
        final int bw = Math.max(1, Math.round(renderWidth * down));
        final int bhi = Math.max(1, Math.round(bh * down));
        exec.execute(() -> {
            Bitmap bm = null;
            if (gen == generation && i >= visFirst - 2 && i <= visLast + 3) {
                try (PdfRenderer.Page page = r.openPage(i)) {
                    bm = Bitmap.createBitmap(bw, bhi, Bitmap.Config.ARGB_8888);
                    bm.eraseColor(Color.WHITE);
                    page.render(bm, null, null, PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY);
                } catch (Throwable t) {
                    bm = null;
                }
            }
            final Bitmap out = bm;
            main.post(() -> {
                if (gen != generation) return;
                pending.remove(i);
                if (out != null) {
                    cache.put(i, out);
                    invalidate();
                }
            });
        });
    }

    private void scheduleDetail() {
        main.removeCallbacks(detailTask);
        if (zoom > 1.05f && count > 0) {
            main.postDelayed(detailTask, 140);
        } else if (!tiles.isEmpty()) {
            tiles = new ArrayList<>();
            tileZoom = -1;
        }
    }

    private void renderDetail() {
        if (exec == null || count == 0 || baseTop == null) return;
        if (!scroller.isFinished() || scaleGestures.isInProgress()
                || (zoomAnim != null && zoomAnim.isRunning())) {
            scheduleDetail();
            return;
        }
        final int w = getWidth(), h = getHeight();
        final float z = zoom, csx = sx, csy = sy;
        int first = pageAt(sy / zoom), last = pageAt((sy + h) / zoom);
        final List<int[]> pages = new ArrayList<>();
        final List<RectF> inters = new ArrayList<>();
        final List<float[]> origins = new ArrayList<>();
        for (int i = first; i <= last; i++) {
            float l = -sx, t = baseTop[i] * z - sy;
            RectF page = new RectF(l, t, l + w * z, t + baseH[i] * z);
            RectF inter = new RectF();
            if (!inter.setIntersect(page, new RectF(0, 0, w, h))) continue;
            if (inter.width() < 2 || inter.height() < 2) continue;
            pages.add(new int[]{i});
            inters.add(inter);
            origins.add(new float[]{l, t, w * z / pw[i]});
        }
        final int tg = ++tileGen;
        final int gen = generation;
        final PdfRenderer r = renderer;
        exec.execute(() -> {
            List<Tile> out = new ArrayList<>();
            for (int k = 0; k < pages.size(); k++) {
                if (tg != tileGen || gen != generation) return;
                int i = pages.get(k)[0];
                RectF inter = inters.get(k);
                float[] o = origins.get(k);
                try (PdfRenderer.Page page = r.openPage(i)) {
                    Bitmap bm = Bitmap.createBitmap((int) Math.ceil(inter.width()),
                            (int) Math.ceil(inter.height()), Bitmap.Config.ARGB_8888);
                    bm.eraseColor(Color.WHITE);
                    Matrix m = new Matrix();
                    m.setScale(o[2], o[2]);
                    m.postTranslate(o[0] - inter.left, o[1] - inter.top);
                    page.render(bm, null, m, PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY);
                    Tile tile = new Tile();
                    tile.bmp = bm;
                    tile.content = new RectF(inter.left + csx, inter.top + csy,
                            inter.left + csx + bm.getWidth(), inter.top + csy + bm.getHeight());
                    out.add(tile);
                } catch (Throwable ignored) {
                }
            }
            main.post(() -> {
                if (tg != tileGen || gen != generation) return;
                tiles = out;
                tileZoom = z;
                invalidate();
            });
        });
    }
}
