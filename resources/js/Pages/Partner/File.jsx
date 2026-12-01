import { Head, router } from '@inertiajs/react';
import { Button, Tag } from 'antd';
import { DownloadOutlined, EditOutlined, EyeOutlined, FileOutlined, LogoutOutlined } from '@ant-design/icons';
import PartnerLayout from './Layout';

export default function PartnerFile({ shareId, fileName, canEdit, allowDownload, expiresAt, office }) {
    const base = `/s/${shareId}`;
    const image = /\.(png|jpe?g|gif|webp|avif|bmp|ico)$/i.test(fileName);
    const pdf = /\.pdf$/i.test(fileName);
    const video = /\.(mp4|m4v|webm|mov)$/i.test(fileName);
    return <PartnerLayout><Head title={fileName} /><section className="partner-document">
        <div className="partner-document-header"><div><h1><FileOutlined />{fileName}</h1><Tag color={canEdit ? 'blue' : 'default'}>{canEdit ? 'Được chỉnh sửa' : 'Chỉ xem'}</Tag><span>Truy cập đến {new Date(expiresAt).toLocaleString('vi-VN')}</span></div>
            <Button icon={<LogoutOutlined />} onClick={() => router.post(`${base}/logout`)}>Đăng xuất</Button></div>
        <div className="partner-document-actions">{office && <Button type="primary" icon={canEdit ? <EditOutlined /> : <EyeOutlined />} href={`${base}/editor`}>{canEdit ? 'Mở để chỉnh sửa' : 'Xem tài liệu'}</Button>}
            {allowDownload && <Button icon={<DownloadOutlined />} href={`${base}/download`}>Tải file</Button>}</div>
        {!office && (image ? <img className="partner-image" src={`${base}/preview`} alt={fileName} /> : pdf ? <iframe className="partner-preview" title={fileName} src={`${base}/preview`} /> : video ? <video className="partner-video" src={`${base}/preview`} controls playsInline controlsList={allowDownload ? undefined : 'nodownload'} /> : <p>Định dạng này chưa hỗ trợ xem trực tiếp.{allowDownload ? ' Bạn có thể tải file để mở trên máy.' : ''}</p>)}
    </section></PartnerLayout>;
}
