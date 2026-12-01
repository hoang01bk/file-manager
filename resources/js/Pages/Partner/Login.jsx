import { useState } from 'react';
import { Head } from '@inertiajs/react';
import axios from 'axios';
import { Alert, Button, Form, Input } from 'antd';
import { LockOutlined } from '@ant-design/icons';
import PartnerLayout from './Layout';

export default function PartnerLogin({ shareId }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const login = async values => {
        setBusy(true); setError('');
        try { await axios.post(`/s/${shareId}/login`, values); window.location.reload(); }
        catch (failure) { setError(Object.values(failure.response?.data?.errors || {}).flat()[0] || failure.response?.data?.message || 'Không đăng nhập được. Vui lòng thử lại.'); setBusy(false); }
    };
    return <PartnerLayout><Head title="Đăng nhập tài liệu được chia sẻ" /><section className="partner-login">
        <div className="partner-lock"><LockOutlined /></div><h1>Mở tài liệu được chia sẻ</h1><p>Nhập username và mật khẩu được gửi cùng đường dẫn này.</p>
        <Form layout="vertical" onFinish={login} disabled={busy}>
            <Form.Item name="username" label="Username" rules={[{ required: true, message: 'Vui lòng nhập username.' }]}><Input autoComplete="username" maxLength={80} autoFocus /></Form.Item>
            <Form.Item name="password" label="Mật khẩu" rules={[{ required: true, message: 'Vui lòng nhập mật khẩu.' }]}><Input.Password autoComplete="current-password" maxLength={128} /></Form.Item>
            {error && <Alert type="error" title={error} showIcon style={{ marginBottom: 18 }} />}
            <Button type="primary" htmlType="submit" block loading={busy}>Mở tài liệu</Button>
        </Form>
    </section></PartnerLayout>;
}
