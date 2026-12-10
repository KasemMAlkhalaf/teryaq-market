import { LoginForm } from '@teryaq/dashboard-kit/shell';

export default function LoginPage() {
  return (
    <LoginForm
      appName="لوحة البائع"
      hint={<>ليس لديك حساب؟ أنشئه من تطبيق ترياق ماركت، ثم ادخل هنا لتقديم طلب البيع.</>}
    />
  );
}
