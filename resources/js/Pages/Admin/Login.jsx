import { Head, useForm } from '@inertiajs/react';
import { Alert, Button, ConfigProvider, Form, Input } from 'antd';
import viVN from 'antd/locale/vi_VN';
import '../../../css/partner.css';

export default function AdminLogin() {
    const form = useForm({ username: '', password: '' });

    return <ConfigProvider locale={viVN}><main className="partner-page">
        <Head title="Đăng nhập quản trị" />
        <section className="partner-login">
            <h1>Đăng nhập quản trị</h1>
            <Form layout="vertical" onFinish={() => form.post('/admin/login', { onFinish: () => form.reset('password') })}>
                <Form.Item label="Tên đăng nhập" htmlFor="admin-username">
                    <Input id="admin-username" autoComplete="username" autoFocus required maxLength={80} value={form.data.username} onChange={event => form.setData('username', event.target.value)} />
                </Form.Item>
                <Form.Item label="Mật khẩu" htmlFor="admin-password">
                    <Input.Password id="admin-password" autoComplete="current-password" required value={form.data.password} onChange={event => form.setData('password', event.target.value)} />
                </Form.Item>
                {Object.values(form.errors)[0] && <Alert type="error" title={Object.values(form.errors)[0]} style={{ marginBottom: 12 }} />}
                <Button type="primary" htmlType="submit" loading={form.processing} block>Đăng nhập</Button>
            </Form>
        </section>
    </main></ConfigProvider>;
}
