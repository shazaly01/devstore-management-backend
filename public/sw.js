// public/sw.js
// عامل الخدمة لتثبيت التطبيق على الجوال: بدون أي تخزين مؤقت حتى يظهر كل تحديث منشور فوراً.
// وظيفته الوحيدة: عند انقطاع الشبكة أثناء فتح صفحة تظهر رسالة واضحة بدل صفحة خطأ المتصفح.
// (العمل الكامل بدون إنترنت خارج النطاق؛ طلبات الـ API والملفات تمر مباشرة للشبكة.)

const OFFLINE_PAGE = `<!doctype html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover" />
<title>لا يوجد اتصال</title>
<style>
  :root { color-scheme: light dark; }
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
         font-family: Cairo, system-ui, sans-serif; text-align: center; padding: 24px; box-sizing: border-box; }
  h1 { font-size: 18px; margin: 0 0 8px; }
  p { font-size: 14px; opacity: .75; margin: 0 0 20px; }
  button { font: inherit; font-weight: 700; padding: 10px 28px; border-radius: 12px; border: 1px solid currentColor;
           background: transparent; color: inherit; }
</style>
</head>
<body>
  <main>
    <h1>لا يوجد اتصال بالإنترنت</h1>
    <p>تحقق من الشبكة ثم أعد المحاولة. طلباتك المحفوظة على الجهاز لن تضيع.</p>
    <button type="button" onclick="location.reload()">إعادة المحاولة</button>
  </main>
</body>
</html>`

self.addEventListener('install', () => {
  self.skipWaiting()
})

self.addEventListener('activate', (event) => {
  event.waitUntil(self.clients.claim())
})

self.addEventListener('fetch', (event) => {
  if (event.request.mode !== 'navigate') return

  event.respondWith(
    fetch(event.request).catch(
      () =>
        new Response(OFFLINE_PAGE, {
          status: 503,
          headers: { 'Content-Type': 'text/html; charset=utf-8' },
        }),
    ),
  )
})
