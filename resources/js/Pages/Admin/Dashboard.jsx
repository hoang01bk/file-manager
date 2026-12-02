import { useEffect, useState } from 'react';
import { Head, router } from '@inertiajs/react';
import axios from 'axios';
import { Alert, App, Button, ConfigProvider, Form, Input, Modal, Popconfirm, Space, Switch, Table, Tabs, Tag } from 'antd';
import viVN from 'antd/locale/vi_VN';

const api = '/admin/api';
const errorText = error => Object.values(error.response?.data?.errors ?? {}).flat()[0] || error.response?.data?.message || 'Không thực hiện được thao tác.';
const dateText = value => new Date(value).toLocaleString('vi-VN');
const actions = { 'user.created': 'Thêm nhân viên', 'user.imported': 'Import Excel', 'user.updated': 'Cập nhật nhân viên', 'share.revoked': 'Thu hồi link' };

export default function AdminDashboard(props) {
    return <ConfigProvider locale={viVN}><App><Dashboard {...props} /></App></ConfigProvider>;
}

function Dashboard({ adminName }) {
    const { message } = App.useApp();
    const [tab, setTab] = useState('users');
    const [query, setQuery] = useState('');
    const [page, setPage] = useState(1);
    const [revision, setRevision] = useState(0);
    const [result, setResult] = useState({ data: [], total: 0 });
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState('');
    const [employee, setEmployee] = useState(null);
    const [importOpen, setImportOpen] = useState(false);
    const refresh = () => setRevision(value => value + 1);

    useEffect(() => {
        const controller = new AbortController();
        setLoading(true);
        setError('');
        axios.get(api + '/' + tab, { params: { page, q: tab === 'users' ? query : undefined }, signal: controller.signal })
            .then(({ data }) => setResult(data))
            .catch(error => {
                if (!controller.signal.aborted) {
                    if (error.response?.status === 401) window.location.assign('/admin/login');
                    else setError(errorText(error));
                }
            })
            .finally(() => { if (!controller.signal.aborted) setLoading(false); });
        return () => controller.abort();
    }, [tab, page, query, revision]);

    const revoke = async id => {
        try {
            await axios.post(api + '/shares/' + id + '/revoke');
            message.success('Đã thu hồi link.');
            refresh();
        } catch (error) {
            message.error(errorText(error));
        }
    };

    const columns = {
        users: [
            { title: 'Mã nhân viên', dataIndex: 'employee_code' },
            { title: 'Họ tên', dataIndex: 'name' },
            { title: 'Trạng thái', dataIndex: 'locked_at', render: value => value ? <Tag color="red">Đã khóa</Tag> : <Tag color="green">Hoạt động</Tag> },
            { title: 'Chia sẻ đối tác', dataIndex: 'can_share', render: value => value ? 'Được cấp' : 'Chưa cấp' },
            { title: 'Thao tác', render: (_, row) => <Button onClick={() => setEmployee(row)}>Chỉnh sửa</Button> },
        ],
        shares: [
            { title: 'File', dataIndex: 'file_name' },
            { title: 'Chủ file', render: (_, row) => row.name + ' · ' + row.employee_code },
            { title: 'Tài khoản đối tác', dataIndex: 'username' },
            { title: 'Quyền', dataIndex: 'can_edit', render: value => value ? 'Xem và sửa' : 'Chỉ xem' },
            { title: 'Hết hạn', dataIndex: 'expires_at', render: dateText },
            { title: 'Thao tác', render: (_, row) => <Popconfirm title="Thu hồi link này?" onConfirm={() => revoke(row.id)}><Button danger>Thu hồi</Button></Popconfirm> },
        ],
        activities: [
            { title: 'Thời gian', dataIndex: 'created_at', render: dateText },
            { title: 'Admin', dataIndex: 'username' },
            { title: 'Thao tác', dataIndex: 'action', render: action => actions[action] ?? action },
            { title: 'Chi tiết', dataIndex: 'details', render: details => <ActivityDetails details={details} /> },
        ],
    };

    return <main className="min-h-screen bg-slate-100 p-4 sm:p-8">
        <Head title="Quản trị" />
        <section className="mx-auto max-w-6xl rounded-2xl bg-white p-4 sm:p-6">
            <header className="flex flex-wrap items-center justify-between gap-3">
                <h1 className="text-2xl font-semibold">Quản trị</h1>
                <Space wrap><span>{adminName}</span><Button href="/">Trang file</Button><Button onClick={() => router.post('/admin/logout')}>Đăng xuất</Button></Space>
            </header>
            <Tabs activeKey={tab} onChange={value => { setTab(value); setPage(1); setResult({ data: [], total: 0 }); }}
                items={[{ key: 'users', label: 'Nhân viên' }, { key: 'shares', label: 'Link đối tác' }, { key: 'activities', label: 'Lịch sử quản trị' }]} />
            {tab === 'users' && <Space wrap className="mb-4">
                <Input.Search placeholder="Tìm theo mã hoặc tên" allowClear maxLength={80} onSearch={value => { setQuery(value); setPage(1); }} />
                <Button type="primary" onClick={() => setEmployee({})}>Thêm nhân viên</Button>
                <Button onClick={() => setImportOpen(true)}>Import Excel</Button>
            </Space>}
            {error && <Alert showIcon type="error" title={error} className="mb-4" />}
            <Table rowKey="id" columns={columns[tab]} dataSource={result.data} loading={loading} scroll={{ x: 'max-content' }}
                pagination={{ current: page, pageSize: 20, total: result.total, showSizeChanger: false, onChange: setPage }} />
        </section>
        {employee && <EmployeeModal employee={employee} onClose={() => setEmployee(null)} onSaved={refresh} />}
        {importOpen && <ImportModal onClose={() => setImportOpen(false)} onSaved={refresh} />}
    </main>;
}

function ActivityDetails({ details }) {
    const data = typeof details === 'string' ? JSON.parse(details) : details;
    if (data.created !== undefined) return `Thêm ${data.created} · Bỏ qua ${data.skipped}`;
    if (data.share_id) return `Link ${data.share_id}`;
    return [
        data.employee_code,
        data.locked === undefined ? '' : data.locked ? 'Đã khóa' : 'Hoạt động',
        data.can_share === undefined ? '' : data.can_share ? 'Được chia sẻ' : 'Chưa cấp chia sẻ',
        data.password_reset ? 'Đã đặt lại mật khẩu' : '',
    ].filter(Boolean).join(' · ');
}

function EmployeeModal({ employee, onClose, onSaved }) {
    const [form] = Form.useForm();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const { message } = App.useApp();

    const save = async values => {
        setBusy(true);
        setError('');
        try {
            if (employee.id) await axios.patch(api + '/users/' + employee.id, values);
            else await axios.post(api + '/users', values);
            message.success('Đã lưu tài khoản.');
            onSaved();
            onClose();
        } catch (error) {
            setError(errorText(error));
        } finally {
            setBusy(false);
        }
    };

    return <Modal open title={employee.id ? 'Chỉnh sửa nhân viên' : 'Thêm nhân viên'} onCancel={() => !busy && onClose()} onOk={() => form.submit()} okText="Lưu" confirmLoading={busy}>
        {error && <Alert type="error" title={error} className="mb-3" />}
        <Form form={form} onFinish={save} disabled={busy} layout="vertical"
            initialValues={{ employee_code: employee.employee_code, name: employee.name, locked: Boolean(employee.locked_at), can_share: Boolean(employee.can_share) }}>
            <Form.Item name="employee_code" label="Mã nhân viên" rules={[{ required: true }]}><Input disabled={Boolean(employee.id)} maxLength={80} /></Form.Item>
            <Form.Item name="name" label="Họ tên" rules={[{ required: true }]}><Input maxLength={255} /></Form.Item>
            <Form.Item name="password" label={employee.id ? 'Mật khẩu mới (không bắt buộc)' : 'Mật khẩu'} rules={[{ required: !employee.id }]}><Input.Password autoComplete="new-password" /></Form.Item>
            {employee.id && <>
                <Form.Item name="locked" label="Khóa tài khoản" valuePropName="checked"><Switch /></Form.Item>
                <Form.Item name="can_share" label="Chia sẻ file cho đối tác" valuePropName="checked"><Switch /></Form.Item>
            </>}
        </Form>
    </Modal>;
}

function ImportModal({ onClose, onSaved }) {
    const { message } = App.useApp();
    const [file, setFile] = useState(null);
    const [preview, setPreview] = useState(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const submit = async commit => {
        setBusy(true);
        setError('');
        const body = new FormData();
        body.append('file', file);
        body.append('commit', commit ? '1' : '0');
        try {
            const { data } = await axios.post(api + '/users/import', body);
            if (!commit) {
                setPreview(data);
                return;
            }
            message.success(`Đã thêm ${data.created} nhân viên, bỏ qua ${data.skipped} dòng.`);
            onSaved();
            onClose();
        } catch (error) {
            setError(errorText(error));
        } finally {
            setBusy(false);
        }
    };

    return <Modal open title="Import nhân viên từ Excel" width={800} footer={null} onCancel={() => !busy && onClose()}>
        <Space wrap className="mb-4">
            <Button href={api + '/users/template'}>Tải file mẫu</Button>
            <input aria-label="Chọn file Excel" type="file" accept=".xlsx" disabled={busy}
                onChange={event => { setFile(event.target.files[0] ?? null); setPreview(null); setError(''); }} />
            <Button disabled={!file} loading={busy && !preview} onClick={() => submit(false)}>Xem trước</Button>
        </Space>
        <p className="mb-3 text-sm">Định dạng cột mã nhân viên là Text trong Excel để giữ số 0 đầu. Mã trùng sẽ được bỏ qua.</p>
        {error && <Alert type="error" title={error} className="mb-3" />}
        {preview && <>
            <Table rowKey="line" size="small" dataSource={preview.rows} pagination={{ pageSize: 10, showSizeChanger: false }} columns={[
                { title: 'Dòng', dataIndex: 'line' }, { title: 'Mã nhân viên', dataIndex: 'employee_code' }, { title: 'Họ tên', dataIndex: 'name' },
                { title: 'Kết quả', dataIndex: 'status', render: status => status === 'ready' ? <Tag color="green">Hợp lệ</Tag> : status },
            ]} />
            <Button type="primary" loading={busy} disabled={!preview.ready} onClick={() => submit(true)}>Import {preview.ready} nhân viên</Button>
        </>}
    </Modal>;
}
