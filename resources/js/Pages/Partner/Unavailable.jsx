import { Head } from '@inertiajs/react';
import { LockOutlined } from '@ant-design/icons';
import PartnerLayout from './Layout';

export default function Unavailable({ message }) {
    return <PartnerLayout><Head title="Truy cập tài liệu" /><section className="partner-login"><div className="partner-lock"><LockOutlined /></div><h1>Truy cập tài liệu</h1><p>{message}</p></section></PartnerLayout>;
}
