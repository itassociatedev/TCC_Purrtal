/** Dates, warranty, depreciation and branch of an asset, as the asset list and the details window show them. */
export const safeFormatDate = (dateString) => {
    if (!dateString) return '-';
    const d = new Date(dateString);
    if (isNaN(d.getTime())) return '-';
    return d.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' });
};

export const isWarrantyExpired = (dateString) => {
    if (!dateString) return false;
    const parts = String(dateString).split('-');
    if (parts.length === 3) {
        const [year, month, day] = parts.map(Number);
        const d = new Date(year, month - 1, day);
        return !isNaN(d.getTime()) && d < new Date();
    }
    return false;
};

export const calculateDepreciationMonths = (dateString) => {
    if (!dateString) return '-';
    const pDate = new Date(dateString);
    const today = new Date();
    if (isNaN(pDate.getTime())) return '-';
    
    const diffDays = Math.floor((today.getTime() - pDate.getTime()) / (1000 * 3600 * 24));
    if (diffDays <=30) return '0 Months';
    
    const months = Math.floor(diffDays / 30); 
    return `${Math.max(0, months)} Months`;
};

export const getDepreciationData = (asset) => {
    const originalValue = parseFloat(asset?.total_value || (asset?.unit_value * asset?.qty)) || 0;
    if (!asset?.purchase_date || originalValue === 0) return { accumulated: 0, current: originalValue };
    
    const pDate = new Date(asset.purchase_date);
    const today = new Date();
    if (isNaN(pDate.getTime())) return { accumulated: 0, current: originalValue };

    const usefulLifeMonths = 60; 
    const diffDays = Math.floor((today.getTime() - pDate.getTime()) / (1000 * 3600 * 24));
    
    let monthsAlive = diffDays < 30 ? 0 : Math.floor(diffDays / 30);
    monthsAlive = Math.max(0, monthsAlive); 
    
    const depreciationRatio = Math.min(monthsAlive / usefulLifeMonths, 1);
    const accumulated = originalValue * depreciationRatio;
    const current = originalValue - accumulated;

    return { accumulated, current };
};

export const getBranchValue = (branchData) => {
    if (!branchData) return '';
    if (typeof branchData === 'object' && branchData.name) return branchData.name;
    return String(branchData);
};
