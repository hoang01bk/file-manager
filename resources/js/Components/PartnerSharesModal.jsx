import { useEffect, useState } from 'react';
import axios from 'axios';
import dayjs from 'dayjs';
import 'dayjs/locale/vi';
import { Alert, Button, Checkbox, DatePicker, Form, Input, Modal, Popconfirm, Select, Spin, Tag, message } from 'antd';
import viDatePicker from 'antd/locale/vi_VN';
import { CopyOutlined, PlusOutlined } from '@ant-design/icons';

const errorText = error => Object.values(error.response?.data?.errors || {}).flat()[0] || error.response?.data?.message || 'Không lưu được link chia sẻ.';

async function copyShareLink(event, url) {
    const input = event.currentTarget.closest('.partner-share-row')?.querySelector('input');
    if (navigator.clipboard?.writeText) {
        try {
            await navigator.clipboard.writeText(url);
            message.success('Đã sao chép link.');
            return;
        } catch { /* Try the selected input when clipboard permission is denied. */ }
    }

    // Clipboard API is unavailable on HTTP dev hostnames. Copy the visible input
    // so the fallback also works within the modal's focus trap.
    if (input) {
        const previousFocus = document.activeElement;
        input.focus();
        input.select();
        input.setSelectionRange(0, input.value.length);
        try {
            if (document.execCommand('copy')) {
                previousFocus?.focus();
                message.success('Đã sao chép link.');
                return;
            }
        } catch { /* Keep the URL selected for manual copying. */ }
        message.info('Đã chọn đường dẫn. Nhấn Ctrl+C để sao chép.');
        return;
    }
    message.error('Không sao chép được link. Vui lòng thử lại.');
}

export default function PartnerSharesModal({ file, scope, onClose, onChanged }) {
    const [form] = Form.useForm();
    const [shares, setShares] = useState([]);
    const [canManage, setCanManage] = useState(false);
    const canEditLinks = canManage && (!file.expired_at || Date.parse(file.expired_at) > Date.now());
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [editing, setEditing] = useState(null);
    const [showForm, setShowForm] = useState(false);
    const [error, setError] = useState('');
    const endpoint = `/partner-shares/${scope}/${file.id}`;
    const office = /\.(docx|xlsx|pptx)$/i.test(file.file_name);
    const handleError = failure => {
        if (failure.response?.status === 403) {
            setShares([]);
            setCanManage(false);
            setShowForm(false);
            form.resetFields();
            onChanged();
            setError('Bạn không có quyền quản lý link chia sẻ đối tác.');
            return;
        }
        setError(errorText(failure));
    };
    const load = async () => {
        setLoading(true);
        try {
            const { data } = await axios.get(endpoint);
            setShares(data.shares);
            setCanManage(true);
        }
        catch (failure) { handleError(failure); }
        finally { setLoading(false); }
    };
    useEffect(() => { load(); }, [endpoint]);
    const edit = share => {
        setEditing(share); setShowForm(true); setError('');
        const expiry = share?.expires_at || new Date(Math.min(Date.now() + 7 * 86400000, file.expired_at ? Date.parse(file.expired_at) : Infinity)).toISOString();
        form.setFieldsValue({ username: share?.username || '', password: '', can_edit: share?.can_edit || false, allow_download: share?.allow_download || false, expires_at: dayjs(expiry).locale('vi') });
    };
    const save = async () => {
        try {
            const values = await form.validateFields();
            setSaving(true); setError('');
            const payload = { ...values, expires_at: values.expires_at.toISOString(), password: values.password || null };
            if (editing) await axios.patch(`${endpoint}/${editing.id}`, payload); else await axios.post(endpoint, payload);
            setShowForm(false); form.resetFields(); message.success('Đã lưu link chia sẻ cho đối tác.'); await load(); onChanged();
        } catch (failure) { if (!failure.errorFields) handleError(failure); }
        finally { setSaving(false); }
    };
    const revoke = async share => {
        setSaving(true);
        try { await axios.post(`${endpoint}/${share.id}/revoke`); await load(); message.success('Đã thu hồi link chia sẻ.'); }
        catch (failure) { handleError(failure); }
        finally { setSaving(false); }
    };
    return <Modal open title="Chia sẻ cho đối tác" width={780} onCancel={() => !saving && onClose()} footer={null} maskClosable={!saving} closable={!saving}>
        <p><strong>{file.file_name}</strong></p>
        <Alert type="info" showIcon title="Đối tác dùng thông tin của từng link, không dùng tài khoản nội bộ." description="File bật chia sẻ sẽ được bảo vệ cả URL gốc; quyền nội bộ dành cho chủ file và người được cấp quyền chỉnh sửa. Hãy lưu tài liệu đang mở trước khi tạo link đầu tiên." style={{ marginBottom: 18 }} />
        {error && <Alert type="error" title={error} showIcon style={{ marginBottom: 16 }} />}
        {loading ? <Spin /> : shares.map(share => {
            const active = !share.revoked_at && Date.parse(share.expires_at) > Date.now();
            return <article key={share.id} className="partner-share-row">
                <div><strong>{share.username}</strong> <Tag color={active ? 'green' : 'default'}>{share.revoked_at ? 'Đã thu hồi' : active ? (share.can_edit ? 'Xem & chỉnh sửa' : 'Chỉ xem') : 'Hết hạn'}</Tag></div>
                <Input readOnly value={share.url} aria-label={`Link chia sẻ ${share.username}`} suffix={<Button size="small" type="text" icon={<CopyOutlined />} aria-label={`Sao chép link ${share.username}`} onClick={event => copyShareLink(event, share.url)} />} />
                <small>Hết hạn: {new Date(share.expires_at).toLocaleString('vi-VN')} · {share.allow_download ? 'Được tải file' : 'Không bật tải file'}</small>
                {!share.revoked_at && <div className="partner-share-row-actions">{canEditLinks && <Button size="small" onClick={() => edit(share)} disabled={saving}>Đổi thông tin / gia hạn</Button>}<Popconfirm title="Thu hồi quyền truy cập của link này?" onConfirm={() => revoke(share)} okText="Thu hồi" cancelText="Hủy"><Button size="small" danger disabled={saving}>Thu hồi</Button></Popconfirm></div>}
            </article>;
        })}
        {canEditLinks && (!showForm ? <Button icon={<PlusOutlined />} onClick={() => edit(null)} disabled={saving || loading}>Tạo link chia sẻ</Button> : <Form form={form} layout="vertical" disabled={saving} style={{ marginTop: 20 }}>
            <h3>{editing ? 'Cập nhật link' : 'Link mới'}</h3>
            <Form.Item name="username" label="Username" rules={[{ required: true }, { pattern: /^[a-zA-Z0-9._@-]{3,80}$/, message: 'Dùng 3–80 ký tự chữ, số, dấu chấm, gạch, @.' }]}><Input autoComplete="off" maxLength={80} /></Form.Item>
            <Form.Item name="password" label={editing ? 'Mật khẩu mới (để trống để giữ nguyên)' : 'Mật khẩu'} rules={editing ? [] : [{ required: true }, { min: 8, message: 'Mật khẩu ít nhất 8 ký tự.' }]}><Input.Password autoComplete="new-password" maxLength={72} /></Form.Item>
            <Form.Item name="can_edit" label="Quyền truy cập"><Select options={[{ value: false, label: 'Chỉ xem' }, { value: true, label: 'Xem và chỉnh sửa', disabled: !office }]} /></Form.Item>
            <Form.Item name="expires_at" label="Hết hạn truy cập" rules={[{ required: true }]}><DatePicker locale={viDatePicker.DatePicker} format="DD/MM/YYYY HH:mm" showTime={{ format: 'HH:mm' }} placeholder="dd/mm/yyyy hh:mm" style={{ width: '100%' }} /></Form.Item>
            <Form.Item name="allow_download" valuePropName="checked"><Checkbox>Cho phép tải file</Checkbox></Form.Item>
            {editing && <p>Đổi thông tin sẽ yêu cầu đối tác đăng nhập lại.</p>}
            <div className="partner-share-row-actions"><Button type="primary" onClick={save} loading={saving}>Lưu link chia sẻ</Button><Button onClick={() => setShowForm(false)} disabled={saving}>Hủy</Button></div>
        </Form>)}
    </Modal>;
}
