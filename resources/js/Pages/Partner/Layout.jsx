import { ConfigProvider } from 'antd';
import viVN from 'antd/locale/vi_VN';
import '../../../css/partner.css';

export default function PartnerLayout({ children }) {
    return <ConfigProvider locale={viVN} theme={{ token: { colorPrimary: '#1a73e8', borderRadius: 12, fontFamily: 'Figtree, "Segoe UI", sans-serif', controlHeight: 42 } }}>
        <main className="partner-page"><header><img src="/favicon.svg" alt="" /><span>Chia sẻ tài liệu</span></header>{children}<footer>Cổng truy cập tài liệu dành cho đối tác</footer></main>
    </ConfigProvider>;
}
