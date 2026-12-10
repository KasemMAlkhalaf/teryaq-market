import { ApiStatus } from '@/components/ApiStatus';

export default function Home() {
  return (
    <main className="mx-auto flex max-w-3xl flex-col gap-6 px-4 py-10">
      <header className="rounded-2xl bg-primary p-6 text-white">
        <p className="text-sm opacity-80">TERYAQ MARKET</p>
        <h1 className="mt-1 text-3xl font-extrabold">ترياق ماركت</h1>
        <p className="mt-2 opacity-90">تسوّق من متاجر متعددة بمكان واحد</p>
      </header>
      <ApiStatus />
      <p className="text-sm text-muted">
        المرحلة 1: هيكل التطبيق فقط. الواجهات الكاملة للزبائن تأتي بالمراحل القادمة.
      </p>
    </main>
  );
}
