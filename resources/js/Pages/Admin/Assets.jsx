import React, { useState, useMemo, useEffect, useRef } from 'react';
import { Head, useForm, router, usePage, Link } from '@inertiajs/react';
import SidebarLayout from '@/Layouts/SidebarLayout';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import InputLabel from '@/Components/InputLabel';
import InputError from '@/Components/InputError';
import { getAssetLinks } from '@/Config/navigation';
import AssetsAccountabilityModal from '@/Pages/Admin/AssetsAccountabilityModal'; 
import AssetsAddAccountabilityFields from '@/Pages/Admin/AssetsAddAccountabilityFields';
import AssetImageSourceButtons from '@/Pages/Admin/AssetImageSourceButtons';
import assetPhotoUrl from '@/Utils/assetPhotoUrl';
import PageNumberInput from '@/Components/PageNumberInput';
import AssetsExportOverviewModal from '@/Pages/Admin/AssetsExportOverviewModal';
import AssetAccountabilityHistory from '@/Pages/Admin/AssetAccountabilityHistory';
import AssetStaffRequests from '@/Pages/Admin/AssetStaffRequests';

const getArray = (val) => {
    if (Array.isArray(val)) return val;
    if (val && Array.isArray(val.data)) return val.data;
    return [];
};

const branchName = branch => typeof branch === 'object' ? branch?.name : branch;
const branchLabel = branch => {
    const name = branchName(branch);
    return typeof branch === 'object' && branch?.parent ? `${name} (${branch.parent})` : name;
};

const getSafeStr = (val) => {
    if (val === null || val === undefined) return '';
    return String(val).toLowerCase().trim();
};

const leaderPriority = (user) => {
    const position = getSafeStr(user?.position?.name || user?.position);
    if (/team leader|\btl\b/.test(position)) return 0;
    if (/supervisor/.test(position)) return 1;
    if (/manager|\bhead\b/.test(position)) return 2;
    return 3;
};

export default function Assets({ auth, assets, suppliers, branches, users, departments, assetOptions = {}, leaderUserIds = [], canArchiveAssets = false, canRecordPaperAcknowledgment = false, canHandleStaffRequests = false, openStaffRequestCount = 0 }) {
    const assetLinks = typeof getAssetLinks === 'function' ? getAssetLinks(auth) : [];
    const { system } = usePage().props;

    // SECURE ROLE CHECKING
    const userRole = getSafeStr(auth?.user?.role?.name || auth?.user?.role);
    const userPosition = getSafeStr(auth?.user?.position?.name || auth?.user?.position);
    const userDepartment = getSafeStr(auth?.user?.department?.name || auth?.user?.department);
    const userName = getSafeStr(auth?.user?.name);
    const userId = String(auth?.user?.id || '');

    const isSuperAdmin = ['admin', 'super admin', 'executive vice president', 'evp', 'director of corporate services and operations'].includes(userRole)
        || ['ralph ranie saura', 'ralph rainie saura', 'reuben mikko s. capuno', 'patrick mimay', 'robert liton', 'donald rey saberon'].includes(userName);
    const isIT = userDepartment.includes('information technology')
        || userDepartment === 'it'
        || /\bit\b|information technology/.test(`${userRole} ${userPosition}`);
    const isItSupervisor = isIT && /\b(supervisor|team leader|tl)\b/.test(`${userRole} ${userPosition}`);
    const isItAssociateOrIntern = isIT && /\b(associate|member|intern)\b/.test(`${userRole} ${userPosition}`);
    const isAudit = userRole.includes('audit') || userPosition.includes('audit') || userDepartment.includes('audit') || userRole.includes('view only');
    const canManageAssets = isSuperAdmin || isItSupervisor || isItAssociateOrIntern;
    const canSeeAllAssets = isSuperAdmin || isIT;
    const isAllowedToView = canSeeAllAssets || !isAudit;

    // SAFE DATA ARRAYS
    const rawAssets = getArray(assets);
    const safeUsers = getArray(users);
    const safeSuppliers = getArray(suppliers);
    const safeDepartments = getArray(departments);
    const configuredCategories = getArray(assetOptions?.categories);
    const configuredStatuses = getArray(assetOptions?.statuses);
    const configuredConditions = getArray(assetOptions?.conditions);
    const areasByBranch = assetOptions?.areasByBranch || {};

    let safeBranches = getArray(branches);
    if (safeBranches.length === 0) safeBranches = getArray(system?.branches);
    if (safeBranches.length === 0) safeBranches = ['Makati', 'Greenhills', 'Alabang'];
    const branchOptions = [...new Set([...safeBranches.map(branchName), 'Unassigned'].filter(Boolean))];

    const allDepartments = [...new Set([
        ...safeDepartments.map(d => typeof d === 'object' ? d.name : d),
        ...rawAssets.map(a => a?.department),
        ...safeUsers.map(u => typeof u?.department === 'object' ? u?.department?.name : u?.department)
    ].filter(Boolean))]
    .filter(dept => String(dept).toUpperCase() !== 'IT')
    .sort();
    const assetDepartments = [...new Set([
        ...safeDepartments.map(d => typeof d === 'object' ? d.name : d),
        ...rawAssets.map(a => a?.department),
        ...safeUsers.map(u => typeof u?.department === 'object' ? u?.department?.name : u?.department)
    ].filter(Boolean))].sort();

    const existingCategories = [...new Set(rawAssets.map(a => a?.category).filter(Boolean))];
    const allCategories = [...new Set([...configuredCategories, ...existingCategories])].sort();

    // GET ALL UNIQUE PERSONNEL FOR FILTER
    const allPersonnel = [...new Set(rawAssets.map(a => a?.user?.name || a?.assigned_personnel).filter(Boolean))].sort();

    // DYNAMIC AREA STATE WITH TARGETED ASSIGNMENT UTILITIES
    // CUSTOM CONFIRMATION DIALOG STATE
    const [confirmDialog, setConfirmDialog] = useState({
        isOpen: false, title: '', message: '', actionType: 'danger', onConfirm: null,
    });
    const triggerConfirm = (title, message, onConfirm, actionType = 'danger') => {
        setConfirmDialog({ isOpen: true, title, message, actionType, onConfirm });
    };
    const closeConfirm = () => setConfirmDialog(prev => ({ ...prev, isOpen: false }));

    // CUSTOM SYSTEM ALERT MODAL STATE
    const [alertDialog, setAlertDialog] = useState({ isOpen: false, title: '', message: '', type: 'success' });
    const closeAlert = () => setAlertDialog(prev => ({ ...prev, isOpen: false }));

    const safeAssets = canSeeAllAssets
        ? rawAssets
        : rawAssets.filter(asset => {
            if (!asset) return false;

            const assetDept = getSafeStr(asset.department);
            const assetPersonnel = getSafeStr(asset.assigned_personnel);
            const assetUserId = String(asset.user_id || '');

            let assignedUserDept = '';
            if (assetUserId !== '') {
                const assignedUser = safeUsers.find(u => String(u.id) === assetUserId);
                if (assignedUser) assignedUserDept = getSafeStr(assignedUser.department?.name || assignedUser.department);
            } else if (assetPersonnel !== '') {
                const assignedUser = safeUsers.find(u => getSafeStr(u.name) === assetPersonnel || assetPersonnel.includes(getSafeStr(u.name)));
                if (assignedUser) assignedUserDept = getSafeStr(assignedUser.department?.name || assignedUser.department);
            }

            const isMyDepartment = (deptToCheck) => {
                if (!deptToCheck || !userDepartment) return false;
                if (deptToCheck === userDepartment) return true;
                const isCheckingIT = deptToCheck === 'it' || deptToCheck === 'information technology';
                const amIIT = userDepartment === 'it' || userDepartment === 'information technology';
                if (isCheckingIT && amIIT) return true;
                return false;
            };

            if (isMyDepartment(assetDept)) return true;
            if (isMyDepartment(assignedUserDept)) return true;
            if (assetUserId !== '' && assetUserId === userId) return true;
            if (assetPersonnel !== '' && userName !== '' && (assetPersonnel.includes(userName) || userName.includes(assetPersonnel))) return true;

            return false;
        });

    const [showColumnDropdown, setShowColumnDropdown] = useState(false);
    const dropdownRef = useRef(null);
    const [visibleColumns, setVisibleColumns] = useState({
        assetTag: true, serialNo: true, modelNo: true, color: true, category: true,
        status: true, condition: true, assignedPersonnel: true, department: true,
        branch: true, area: true, supplier: true, purchasedDate: true, warrantyExp: true,
        depreciationMonths: true, qty: true, unitValue: true, totalValue: true, depreciation: true,  
        currentValue: true, acknowledgment: true,  
    });
    
    const [tempVisibleColumns, setTempVisibleColumns] = useState(visibleColumns);

    const columnLabels = {
        assetTag: 'Asset Tag', serialNo: 'Serial No.', modelNo: 'Model No.', color: 'Color',
        category: 'Category', status: 'Status', condition: 'Condition', assignedPersonnel: 'Assigned Personnel',
        department: 'Department', branch: 'Branch', area: 'Area', supplier: 'Supplier',
        purchasedDate: 'Purchased Date', warrantyExp: 'Warranty Exp.', depreciationMonths: 'Depreciation (Months)', 
        qty: 'Qty', unitValue: 'Unit Value', totalValue: 'Total Value', depreciation: 'Acc. Depreciation', 
        currentValue: 'Current Book Value', acknowledgment: 'Acknowledgment', 
    };

    const openColumnDropdown = () => {
        setTempVisibleColumns(visibleColumns);
        setShowColumnDropdown(true);
    };

    const allColumnsSelected = Object.keys(tempVisibleColumns).length > 0 && Object.values(tempVisibleColumns).every(Boolean);
    const toggleAllColumns = () => {
        const next = {};
        Object.keys(tempVisibleColumns).forEach(k => next[k] = !allColumnsSelected);
        setTempVisibleColumns(next);
    };

    const applyColumnFilters = () => {
        setVisibleColumns(tempVisibleColumns);
        setShowColumnDropdown(false);
    };

    useEffect(() => {
        const handleClickOutside = (event) => {
            if (dropdownRef.current && !dropdownRef.current.contains(event.target)) setShowColumnDropdown(false);
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const classifications = ['Capex', 'Non-Capex', 'Consumable'];
    const conditions = [...new Set([...configuredConditions, ...rawAssets.map(asset => asset?.condition).filter(Boolean)])].sort();

    const createFilterState = () => ({
        search: '', filterCategory: '', filterDept: '', filterBranch: '', filterCondition: '',
        filterWarranty: '', filterPersonnel: '', dateRangeType: 'All Time', customStartDate: '', customEndDate: '',
        filterAcknowledgment: '', filterClearance: '',
    });
    const [activeTab, setActiveTab] = useState('overview');
    const [filters, setFilters] = useState(createFilterState);
    const activeFilters = filters;
    const updateActiveFilter = (key, value) => {
        setFilters(previous => ({ ...previous, [key]: value }));
    };
    const {
        search, filterCategory, filterDept, filterBranch, filterCondition, filterWarranty,
        filterPersonnel, dateRangeType, customStartDate, customEndDate, filterAcknowledgment, filterClearance,
    } = activeFilters;
    
    const [selectedAssets, setSelectedAssets] = useState([]);
    const [showOnlySelected, setShowOnlySelected] = useState(false);
    const [currentPage, setCurrentPage] = useState(1);
    const paginationScrollY = useRef(null);

    const [isModalOpen, setIsModalOpen] = useState(false);
    const assetFormRef = useRef(null);
    const openAddQueryHandledRef = useRef(false);
    const [isEditMode, setIsEditMode] = useState(false);
    const [isViewModalOpen, setIsViewModalOpen] = useState(false);
    const [viewingAsset, setViewingAsset] = useState(null);
    const [isAssetPhotoExpanded, setIsAssetPhotoExpanded] = useState(false);
    const [assetPhotoLoadFailed, setAssetPhotoLoadFailed] = useState(false);
    const [isTransferModalOpen, setIsTransferModalOpen] = useState(false);
    const [isBulkTransferModalOpen, setIsBulkTransferModalOpen] = useState(false);
    const [isAccountabilityModalOpen, setIsAccountabilityModalOpen] = useState(false);
    const [isExportOverviewOpen, setIsExportOverviewOpen] = useState(false);
    const [selectedAssetForAccountability, setSelectedAssetForAccountability] = useState(null);
    
    const [isImportModalOpen, setIsImportModalOpen] = useState(false);
    const [importFile, setImportFile] = useState(null);
    const [isUploading, setIsUploading] = useState(false);
    const [importError, setImportError] = useState('');
    const [importFallbackBranch, setImportFallbackBranch] = useState('');
    const [isSavedImportsOpen, setIsSavedImportsOpen] = useState(false);
    const [savedImports, setSavedImports] = useState([]);
    const [savedImportsLoading, setSavedImportsLoading] = useState(false);
    const [savedImportsPage, setSavedImportsPage] = useState(1);
    const [savedImportsLastPage, setSavedImportsLastPage] = useState(1);
    const [savedImportsTotal, setSavedImportsTotal] = useState(0);
    const [importDeleteConfirmation, setImportDeleteConfirmation] = useState({ stage: 0, batch: null });
    const [isReversingImport, setIsReversingImport] = useState(false);

    const [userSearchTerm, setUserSearchTerm] = useState('');
    const [isUserDropdownOpen, setIsUserDropdownOpen] = useState(false);
    const [sharedEmployeeSearch, setSharedEmployeeSearch] = useState('');
    const [isSharedEmployeeDropdownOpen, setIsSharedEmployeeDropdownOpen] = useState(false);
    const sharedEmployeeSearchInputRef = useRef(null);
    const [imagePreview, setImagePreview] = useState(null);
    // Add Asset with quantity 2 or more: one set of per-unit details (serial, model, color, remarks, condition, photo) per tag.
    const [unitIndex, setUnitIndex] = useState(0);
    const [previewTags, setPreviewTags] = useState([]);
    const [unitPreviews, setUnitPreviews] = useState({});

    const { data, setData, post, put, processing, reset, clearErrors, errors, setError, transform } = useForm({
        id: '', name: '', asset_tag: '', category: '', classification: '', department: '',
        branch: '', user_id: '', assigned_personnel: '', area: '', purchase_date: '', supplier_id: '', supplier_name: '',
        warranty_expiration: '', condition: 'Good', unit_value: 0, qty: 1, asset_status: 'New',
        accountability_type: 'personal', user_ids: [], team_leader_id: '',
        model_no: '', serial_no: '', color: '', remarks: '', image: null
    });
    const categoryOptionsFor = selected => [...new Set([...configuredCategories, ...(selected ? [selected] : [])])].sort();
    const conditionOptionsFor = selected => [...new Set([...configuredConditions, ...(selected ? [selected] : [])])].sort();
    const statusOptionsFor = selected => [...new Set([...configuredStatuses, ...(selected ? [selected] : [])])].sort();
    const areaOptionsFor = (branch, selected) => [...new Set([
        ...getArray(areasByBranch[branch]),
        ...(selected ? [selected] : []),
    ])].sort();
    const changeAssetBranch = branch => {
        const validAreas = getArray(areasByBranch[branch]);
        setData({ ...data, branch, area: validAreas.includes(data.area) ? data.area : '' });
    };

    const bulkTransferForm = useForm({
        ids: [], user_id: '', user_ids: [], team_leader_id: '', accountability_type: 'personal', assigned_personnel: '', department: '', branch: '', area: '', asset_status: 'Assigned',
    });
    const transferScopeRef = useRef(null);
    const selectedTransferUsers = useMemo(() => (data?.user_ids || []).map(id => safeUsers.find(user => Number(user.id) === Number(id))).filter(Boolean), [data?.user_ids, safeUsers]);
    const transferLeaderCandidates = useMemo(() => {
        const selectedLeaders = selectedTransferUsers.filter(user => leaderUserIds.map(Number).includes(Number(user.id)));
        const candidates = selectedLeaders.length ? selectedLeaders : selectedTransferUsers;
        return [...candidates].sort((a, b) => leaderPriority(a) - leaderPriority(b));
    }, [leaderUserIds, selectedTransferUsers]);
    const sharedEmployeeChoices = useMemo(() => {
        const selectedIds = new Set((data?.user_ids || []).map(Number));
        const searchTerm = getSafeStr(sharedEmployeeSearch);

        return safeUsers.filter(user => {
            if (!user?.id || selectedIds.has(Number(user.id))) return false;

            const details = `${user.name} ${user.position?.name || user.position} ${user.department?.name || user.department}`;
            return getSafeStr(details).includes(searchTerm);
        });
    }, [data?.user_ids, safeUsers, sharedEmployeeSearch]);
    const selectSharedEmployee = user => {
        const selectedIds = data.user_ids || [];
        if (selectedIds.some(id => Number(id) === Number(user.id))) return;

        setData('user_ids', [...selectedIds, Number(user.id)]);
        setSharedEmployeeSearch('');
        setIsSharedEmployeeDropdownOpen(true);
        sharedEmployeeSearchInputRef.current?.focus();
    };

    useEffect(() => {
        if (!isTransferModalOpen) {
            transferScopeRef.current = null;
            return;
        }
        if (data.accountability_type !== 'shared') {
            transferScopeRef.current = null;
            return;
        }

        const branch = getSafeStr(data.branch);
        const department = getSafeStr(data.department);
        const scopeKey = `${branch}|${department}`;
        if (transferScopeRef.current === scopeKey) return;
        const previousScope = transferScopeRef.current;
        transferScopeRef.current = scopeKey;
        if (!branch && !department) {
            if (previousScope !== null) setData({ ...data, user_ids: [], team_leader_id: '' });
            return;
        }

        const selectedBranch = safeBranches.find(location => getSafeStr(branchName(location)) === branch);
        const employeeBranchNames = [branch, getSafeStr(selectedBranch?.parent)].filter(Boolean);
        const autoSelected = safeUsers.filter(user => {
            const userBranches = [user.branch?.name || user.branch, user.branch_name, ...(user.branches || []).map(item => item?.name || item)];
            const userDepartment = getSafeStr(user.department?.name || user.department);
            const matchesBranch = !branch || userBranches.some(value => employeeBranchNames.includes(getSafeStr(value?.name || value)));
            return matchesBranch && (!department || userDepartment === department);
        });
        const userIds = autoSelected.map(user => Number(user.id));
        const automaticLeader = autoSelected
            .filter(user => leaderUserIds.map(Number).includes(Number(user.id)))
            .sort((a, b) => leaderPriority(a) - leaderPriority(b))[0];
        setData({ ...data, user_ids: userIds, team_leader_id: automaticLeader?.id || '' });
    }, [isTransferModalOpen, data.accountability_type, data.branch, data.department, safeUsers, leaderUserIds]);

    const safeFormatDate = (dateString) => {
        if (!dateString) return '-';
        const d = new Date(dateString);
        if (isNaN(d.getTime())) return '-';
        return d.toLocaleDateString('en-US', { month: 'short', day: '2-digit', year: 'numeric' });
    };

    const isWarrantyExpired = (dateString) => {
        if (!dateString) return false;
        const parts = String(dateString).split('-');
        if (parts.length === 3) {
            const [year, month, day] = parts.map(Number);
            const d = new Date(year, month - 1, day);
            return !isNaN(d.getTime()) && d < new Date();
        }
        return false;
    };

    const calculateDepreciationMonths = (dateString) => {
        if (!dateString) return '-';
        const pDate = new Date(dateString);
        const today = new Date();
        if (isNaN(pDate.getTime())) return '-';
        
        const diffDays = Math.floor((today.getTime() - pDate.getTime()) / (1000 * 3600 * 24));
        if (diffDays <=30) return '0 Months';
        
        const months = Math.floor(diffDays / 30); 
        return `${Math.max(0, months)} Months`;
    };

    const getDepreciationData = (asset) => {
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

    const getBranchValue = (branchData) => {
        if (!branchData) return '';
        if (typeof branchData === 'object' && branchData.name) return branchData.name;
        return String(branchData);
    };

    const getSelectedUserName = (userId) => {
        if (!userId) return '';
        const user = safeUsers.find(u => String(u?.id) === String(userId));
        return user ? String(user?.name || '') : '';
    };

    const isDateInRange = (asset, type, start, end) => {
        if (type === 'All Time') return true;
        const rawDate = asset?.purchase_date || asset?.created_at;
        if (!rawDate) return false;

        const dateString = String(rawDate).split('T')[0].split(' ')[0];
        const parts = dateString.split('-');
        if (parts.length !== 3) return false;
        const [year, month, day] = parts.map(Number);
        if (!year || !month || !day) return false;

        const assetDate = new Date(year, month - 1, day);
        const now = new Date();
        const today = new Date(now.getFullYear(), now.getMonth(), now.getDate());

        if (type === 'Today') return assetDate.getTime() === today.getTime();
        if (type === 'This Week') {
            const startOfWeek = new Date(today);
            startOfWeek.setDate(today.getDate() - today.getDay()); 
            const endOfWeek = new Date(startOfWeek);
            endOfWeek.setDate(startOfWeek.getDate() + 6); 
            return assetDate >= startOfWeek && assetDate <= endOfWeek;
        }
        if (type === 'This Month') return assetDate.getMonth() === today.getMonth() && assetDate.getFullYear() === today.getFullYear();
        if (type === 'This Year') return assetDate.getFullYear() === today.getFullYear();
        if (type === 'Custom Range') {
            const s = start ? new Date(start.split('-')[0], start.split('-')[1] - 1, start.split('-')[2]) : null;
            const e = end ? new Date(end.split('-')[0], end.split('-')[1] - 1, end.split('-')[2]) : null;
            if (s && e) return assetDate >= s && assetDate <= e;
            if (s) return assetDate >= s;
            if (e) return assetDate <= e;
            return true; 
        }
        return true;
    };

    const matchesAssetFilters = (asset, filters) => {
        if (!asset) return false;

        const searchTerm = getSafeStr(filters.search);
        const matchesSearch = !searchTerm || [
            asset?.name,
            asset?.asset_tag,
            asset?.serial_no,
            asset?.model_no,
            asset?.user?.name || asset?.assigned_personnel,
        ].some(value => getSafeStr(value).includes(searchTerm));

        const selectedBranch = getSafeStr(filters.filterBranch);
        const assetBranch = getSafeStr(getBranchValue(asset?.branch));
        const matchesBranch = !selectedBranch
            || (selectedBranch === 'unassigned' ? !assetBranch : assetBranch === selectedBranch);

        const matchesCategory = !filters.filterCategory
            || getSafeStr(asset?.category) === getSafeStr(filters.filterCategory);
        const matchesDept = !filters.filterDept
            || getSafeStr(asset?.department) === getSafeStr(filters.filterDept);
        const matchesCondition = !filters.filterCondition
            || getSafeStr(asset?.condition) === getSafeStr(filters.filterCondition);
        const matchesPersonnel = !filters.filterPersonnel
            || (filters.filterPersonnel === '__unassigned__'
                ? !getSafeStr(asset?.user?.name || asset?.assigned_personnel)
                : getSafeStr(asset?.user?.name || asset?.assigned_personnel) === getSafeStr(filters.filterPersonnel));
        const matchesDate = isDateInRange(asset, filters.dateRangeType, filters.customStartDate, filters.customEndDate);

        let matchesWarranty = true;
        if (filters.filterWarranty === 'Valid') {
            matchesWarranty = Boolean(asset?.warranty_expiration) && !isWarrantyExpired(asset.warranty_expiration);
        } else if (filters.filterWarranty === 'Expired') {
            matchesWarranty = isWarrantyExpired(asset.warranty_expiration);
        }

        // "Pending acknowledgment" includes shared assets where only some holders have acknowledged.
        const matchesAcknowledgment = !filters.filterAcknowledgment
            || (filters.filterAcknowledgment === 'pending'
                ? ['pending', 'mixed'].includes(asset?.acknowledgment_status)
                : asset?.acknowledgment_status === filters.filterAcknowledgment);

        // Clearance: assets still held by disabled employees, or shared assets left without an active leader.
        const matchesClearance = !filters.filterClearance
            || (filters.filterClearance === 'disabled'
                ? (asset?.disabled_holders || []).length > 0
                : Boolean(asset?.needs_new_leader));

        return matchesSearch && matchesBranch && matchesCategory && matchesDept
            && matchesCondition && matchesPersonnel && matchesDate && matchesWarranty && matchesAcknowledgment && matchesClearance;
    };

    const stats = useMemo(() => {
        let totalItems = 0; let totalValue = 0; let needsMaintenance = 0; let totalCurrentValue = 0; let totalAccumulatedDepreciation = 0;
        const branchBreakdown = {};
        const conditionBreakdown = { 'Good': 0, 'Broken': 0, 'For Repair': 0, 'Defective': 0, 'For checking': 0, 'Missing': 0, 'Obsolete': 0 };
        const maintenanceConditions = new Set(conditions.map(getSafeStr).filter(condition => !['good', 'excellent', 'fair'].includes(condition)));
        const uniquePersonnel = new Set();

        safeBranches.forEach(b => {
            const bName = typeof b === 'object' ? (b?.name || '') : String(b);
            if (bName) branchBreakdown[bName] = { items: 0, value: 0, currentValue: 0 };
        });

        safeAssets.forEach(asset => {
            if (!asset) return; 

            if (!matchesAssetFilters(asset, activeFilters)) return;

            const qty = Number(asset?.qty || 1);
            let val = 0;
            if (asset?.total_value) val = parseFloat(asset.total_value);
            else if (asset?.unit_value) val = parseFloat(asset.unit_value) * qty;
            if (isNaN(val)) val = 0;
            
            const depData = getDepreciationData(asset);
            
            totalItems += qty;
            totalValue += val;
            totalCurrentValue += depData.current;
            totalAccumulatedDepreciation += depData.accumulated;
            
            if (asset?.user_id) uniquePersonnel.add(`id_${asset.user_id}`);
            else if (asset?.assigned_personnel) uniquePersonnel.add(`name_${getSafeStr(asset.assigned_personnel)}`);

            if (maintenanceConditions.has(getSafeStr(asset?.condition))) needsMaintenance++;

            const branchKey = getBranchValue(asset?.branch) || 'Unassigned';
            if (!branchBreakdown[branchKey]) branchBreakdown[branchKey] = { items: 0, value: 0, currentValue: 0 };
            branchBreakdown[branchKey].items += qty;
            branchBreakdown[branchKey].value += val;
            branchBreakdown[branchKey].currentValue += depData.current;

            const cond = asset?.condition || 'Good';
            conditionBreakdown[cond] = (conditionBreakdown[cond] || 0) + qty;
        });

        const assignedCount = uniquePersonnel.size;

        return { totalItems, totalValue, totalCurrentValue, totalAccumulatedDepreciation, assignedCount, needsMaintenance, branchBreakdown, conditionBreakdown };
    }, [safeAssets, safeBranches, activeFilters, conditions]);

    const filteredAssets = useMemo(() => {
        return safeAssets.filter(asset => matchesAssetFilters(asset, activeFilters));
    }, [safeAssets, activeFilters]);

    const displayedAssets = useMemo(() => {
        let processed = [...filteredAssets];
        if (showOnlySelected) {
            processed = processed.filter(a => selectedAssets.includes(a.id));
        }
        // Ticked rows stay where they are (they are no longer moved to the top of the list).
        return processed;
    }, [filteredAssets, selectedAssets, showOnlySelected]);

    // 10 rows per page normally. While searching or filtering, the page grows to fit every match, so there is nothing to page through.
    const isFiltering = Boolean(search || filterPersonnel || filterWarranty || filterAcknowledgment || filterClearance || filterCondition || filterBranch || filterCategory || filterDept || dateRangeType !== 'All Time' || showOnlySelected);
    const pageSize = isFiltering ? Math.max(10, displayedAssets.length) : 10;
    const totalPages = Math.max(1, Math.ceil(displayedAssets.length / pageSize));
    const paginatedAssets = useMemo(() => {
        const start = (currentPage - 1) * pageSize;
        return displayedAssets.slice(start, start + pageSize);
    }, [displayedAssets, currentPage, pageSize]);
    useEffect(() => {
        if (currentPage > totalPages) setCurrentPage(totalPages);
    }, [currentPage, totalPages]);
    useEffect(() => {
        if (paginationScrollY.current === null) return;
        const scrollY = paginationScrollY.current;
        paginationScrollY.current = null;
        requestAnimationFrame(() => window.scrollTo({ top: scrollY, behavior: 'auto' }));
    }, [currentPage]);
    const changePage = (page) => {
        paginationScrollY.current = window.scrollY;
        setCurrentPage(Math.max(1, Math.min(totalPages, page)));
    };

    const handleToggleSelectAll = () => {
        if (selectedAssets.length > 0) {
            setSelectedAssets([]);
            setShowOnlySelected(false);
        } else {
            handleSelectAllMatching();
        }
    };

    // Select All: every asset that matches the current search and filters, on every page (everything when nothing is filtered).
    const handleSelectAllMatching = () => setSelectedAssets(prev => [...new Set([...prev, ...filteredAssets.map(a => a?.id).filter(Boolean)])]);
    // The checkbox in the table header: only the rows visible on this page.
    const handleSelectVisible = () => setSelectedAssets(prev => [...new Set([...prev, ...paginatedAssets.map(a => a?.id).filter(Boolean)])]);
    const handleDeselectAll = () => { setSelectedAssets([]); setShowOnlySelected(false); };
    const handleSelectOne = (e, id) => setSelectedAssets(prev => e.target.checked ? [...prev, id] : prev.filter(item => item !== id));

    const openBulkTransferModal = () => { bulkTransferForm.reset(); bulkTransferForm.clearErrors(); bulkTransferForm.setData('ids', selectedAssets); setIsBulkTransferModalOpen(true); };
    const closeBulkTransferModal = () => { setIsBulkTransferModalOpen(false); bulkTransferForm.reset(); };
    
    const handleBulkTransferSubmit = (e) => { 
        e.preventDefault(); 
        router.post(route('admin.assets.bulk-transfer'), 
            { ids: selectedAssets, user_id: bulkTransferForm.data.user_id, user_ids: bulkTransferForm.data.accountability_type === 'shared' ? bulkTransferForm.data.user_ids : [bulkTransferForm.data.user_id].filter(Boolean), team_leader_id: bulkTransferForm.data.accountability_type === 'shared' ? bulkTransferForm.data.team_leader_id : bulkTransferForm.data.user_id, accountability_type: bulkTransferForm.data.accountability_type, branch: bulkTransferForm.data.branch, department: bulkTransferForm.data.department },
            { preserveScroll: true, onSuccess: () => { closeBulkTransferModal(); setSelectedAssets([]); setShowOnlySelected(false); } }
        ); 
    };
    
    // Records that the selected assets' holders signed the paper accountability form (today's date).
    const handleBulkPaperAcknowledgment = () => {
        const assignmentIds = safeAssets
            .filter(asset => selectedAssets.includes(asset?.id))
            .flatMap(asset => asset?.pending_assignment_ids || []);
        if (assignmentIds.length === 0) {
            triggerConfirm('Nothing to mark', 'Every holder of the selected assets has already acknowledged them.', closeConfirm, 'info');
            return;
        }
        triggerConfirm(
            'Mark Paper Acknowledged',
            `Record that ${assignmentIds.length} pending holder assignment(s) on the selected assets were acknowledged on a signed paper form today?`,
            () => router.post(route('admin.assets.assignments.acknowledge-paper-bulk'), { assignment_ids: assignmentIds }, { preserveScroll: true, onSuccess: () => { setSelectedAssets([]); setShowOnlySelected(false); } }),
            'info'
        );
    };

    const handleBulkArchive = () => {
        triggerConfirm(
            'Archive Selected Assets',
            `Move ${selectedAssets.length} selected asset(s) to Archived Assets? They will no longer appear in the overview.`,
            () => {
                router.post(route('admin.assets.bulk-archive'), { ids: selectedAssets }, { preserveScroll: true, onSuccess: () => { setSelectedAssets([]); setShowOnlySelected(false); } });
            },
            'warning'
        );
    };

    const handleUnassign = () => {
        triggerConfirm(
            'Unassign selected assets',
            `Unassign ${selectedAssets.length} selected asset(s) and move them to In Storage?`,
            () => router.post(route('admin.assets.unassign'), { ids: selectedAssets }, { preserveScroll: true, onSuccess: () => { setSelectedAssets([]); setShowOnlySelected(false); } }),
            'danger'
        );
    };

    const clearAllFilters = () => {
        setFilters(createFilterState());
        setCurrentPage(1);
    };

    const renderColumnSelector = () => (
        <div ref={dropdownRef} className="relative">
            <SecondaryButton onClick={openColumnDropdown} className="!border-gray-300 text-gray-700 bg-white hover:bg-gray-50 shadow-sm py-2 justify-center gap-2 whitespace-nowrap h-full">
                <svg className="w-4 h-4 text-gray-500" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth="2"><path strokeLinecap="round" strokeLinejoin="round" d="M9 17V7m0 10a2 2 0 01-2 2H5a2 2 0 01-2-2V7a2 2 0 012-2h2a2 2 0 012 2m0 10a2 2 0 002 2h2a2 2 0 002-2M9 7a2 2 0 012-2h2a2 2 0 012 2m0 10V7m0 10a2 2 0 002 2h2a2 2 0 002-2V7a2 2 0 00-2-2h-2a2 2 0 00-2 2" /></svg>
                Columns
            </SecondaryButton>
            {showColumnDropdown && (
                <div onMouseDown={e => e.stopPropagation()} onClick={e => e.stopPropagation()} className="absolute left-0 mt-2 w-64 bg-white border border-gray-200 rounded-md shadow-xl z-50 p-2 max-h-[32rem] flex flex-col">
                    <div className="text-xs font-bold text-gray-400 uppercase tracking-wider mb-2 px-2 pb-1 border-b flex justify-between items-center">
                        <span>Display Columns</span>
                        <button type="button" onClick={toggleAllColumns} className={`text-[10px] uppercase tracking-wider font-bold ${allColumnsSelected ? 'text-gray-500 hover:text-gray-700' : 'text-indigo-600 hover:text-indigo-800'}`}>
                            {allColumnsSelected ? 'Deselect All' : 'Select All'}
                        </button>
                    </div>
                    <div className="overflow-y-auto flex-1">
                        {Object.keys(tempVisibleColumns).map(col => (
                            <label key={col} className="flex items-center px-2 py-1.5 hover:bg-indigo-50 rounded cursor-pointer text-sm text-gray-700 font-medium transition-colors">
                                <input type="checkbox" className="rounded border-gray-300 text-indigo-600 shadow-sm mr-3 focus:ring-indigo-500 h-4 w-4" checked={Boolean(tempVisibleColumns[col])} onChange={e => setTempVisibleColumns(prev => ({ ...prev, [col]: e.target.checked }))} />
                                {columnLabels[col]}
                            </label>
                        ))}
                    </div>
                    <div className="border-t border-gray-200 pt-2 mt-2 px-2">
                        <PrimaryButton type="button" onClick={applyColumnFilters} className="w-full justify-center !py-1.5 text-xs font-black uppercase tracking-wider">Confirm Filter</PrimaryButton>
                    </div>
                </div>
            )}
        </div>
    );

    const renderFilterPanel = () => (
        <div className="bg-gray-50 p-4 rounded-lg border border-gray-200 mb-2">
            <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-7 gap-4 items-end">
            <div className="w-full">
                <InputLabel value="Date Range" className="font-black tracking-tighter text-xs" />
                <select className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={dateRangeType} onChange={e => { updateActiveFilter('dateRangeType', e.target.value); setCurrentPage(1); if (e.target.value !== 'Custom Range') { updateActiveFilter('customStartDate', ''); updateActiveFilter('customEndDate', ''); } }}>
                    <option value="All Time">All Time</option><option value="Today">Today</option><option value="This Week">This Week</option><option value="This Month">This Month</option><option value="This Year">This Year</option><option value="Custom Range">Custom Range</option>
                </select>
            </div>
            {dateRangeType === 'Custom Range' && (
                <div className="col-span-1 sm:col-span-2 flex items-end gap-2">
                    <div className="min-w-0 flex-1"><InputLabel value="From" className="font-black tracking-tighter text-xs" /><input type="date" className="mt-1 block w-full min-w-0 border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={customStartDate} onChange={e => { updateActiveFilter('customStartDate', e.target.value); setCurrentPage(1); }} /></div>
                    <div className="min-w-0 flex-1"><InputLabel value="To" className="font-black tracking-tighter text-xs" /><input type="date" className="mt-1 block w-full min-w-0 border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={customEndDate} onChange={e => { updateActiveFilter('customEndDate', e.target.value); setCurrentPage(1); }} /></div>
                </div>
            )}
            <div className="w-full">
                <InputLabel value="Assigned To" className="font-black tracking-tighter text-xs" />
                <select className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={filterPersonnel} onChange={e => { updateActiveFilter('filterPersonnel', e.target.value); setCurrentPage(1); }}>
                    <option value="">All Personnel</option>
                    <option value="__unassigned__">Unassigned</option>
                    {allPersonnel.map((p, idx) => <option key={idx} value={p}>{p}</option>)}
                </select>
            </div>
            <div className="w-full"><InputLabel value="Condition" className="font-black tracking-tighter text-xs" /><select className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={filterCondition} onChange={e => { updateActiveFilter('filterCondition', e.target.value); setCurrentPage(1); }}><option value="">All</option>{conditions.map(condition => <option key={condition} value={condition}>{condition}</option>)}</select></div>
            <div className="w-full"><InputLabel value="Branch" className="font-black tracking-tighter text-xs" /><select className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={filterBranch} onChange={e => { updateActiveFilter('filterBranch', e.target.value); setCurrentPage(1); }}><option value="">All Branches</option>{branchOptions.map((branch, idx) => { const location = safeBranches.find(item => branchName(item) === branch); return <option key={idx} value={branch}>{branchLabel(location) || branch}</option>; })}</select></div>
            <div className="w-full"><InputLabel value="Category" className="font-black tracking-tighter text-xs" /><select className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={filterCategory} onChange={e => { updateActiveFilter('filterCategory', e.target.value); setCurrentPage(1); }}><option value="">All Categories</option>{allCategories.map(c => <option key={c} value={c}>{c}</option>)}</select></div>
            {isSuperAdmin && (
                <div className="w-full">
                    <InputLabel value="Department" className="font-black tracking-tighter text-xs" />
                    <select className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={filterDept} onChange={e => { updateActiveFilter('filterDept', e.target.value); setCurrentPage(1); }}>
                        <option value="">All Depts</option>
                        {allDepartments.map(d => <option key={d} value={d}>{d}</option>)}
                    </select>
                </div>
            )}
            <button type="button" onClick={clearAllFilters} title="Remove All Filters" className="w-full min-w-0 truncate text-xs font-black uppercase tracking-wider text-gray-600 hover:text-indigo-800 bg-white px-4 py-2 rounded shadow-sm border border-gray-300">Remove All Filters</button>
            </div>
            {activeTab === 'assetList' && (
                <div className="flex flex-wrap gap-4 items-end mt-4 pt-4 border-t border-gray-200">
                    <div className="flex-1 min-w-[240px]"><InputLabel value="Search Assets" className="font-black tracking-tighter text-xs" /><TextInput className="w-full mt-1 text-xs font-bold" placeholder="Search by name, tag, serial, model, or personnel..." value={search} onChange={e => { updateActiveFilter('search', e.target.value); setCurrentPage(1); }} /></div>
                    <div className="w-36">
                        <InputLabel value="Warranty" className="font-black tracking-tighter text-xs" />
                        <select className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={filterWarranty} onChange={e => { updateActiveFilter('filterWarranty', e.target.value); setCurrentPage(1); }}>
                            <option value="">All</option><option value="Valid">Valid Warranty</option><option value="Expired">Expired</option>
                        </select>
                    </div>
                    <div className="w-44">
                        <InputLabel htmlFor="filter-acknowledgment" value="Acknowledgment" className="font-black tracking-tighter text-xs" />
                        <select id="filter-acknowledgment" className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={filterAcknowledgment} onChange={e => { updateActiveFilter('filterAcknowledgment', e.target.value); setCurrentPage(1); }}>
                            <option value="">All</option><option value="pending">Pending acknowledgment</option><option value="acknowledged">Acknowledged</option>
                        </select>
                    </div>
                    {canRecordPaperAcknowledgment && (
                        <div className="w-52">
                            <InputLabel htmlFor="filter-clearance" value="Clearance" className="font-black tracking-tighter text-xs" />
                            <select id="filter-clearance" className="mt-1 block w-full border-gray-300 rounded-md shadow-sm text-xs font-bold py-2" value={filterClearance} onChange={e => { updateActiveFilter('filterClearance', e.target.value); setCurrentPage(1); }}>
                                <option value="">All</option><option value="disabled">Held by disabled employees</option><option value="leader">Needs new leader</option>
                            </select>
                        </div>
                    )}
                    {renderColumnSelector()}
                </div>
            )}
        </div>
    );

    const openAddModal = () => {
        setActiveTab('addAsset');
        setCurrentPage(1);
        setIsEditMode(false); reset(); setImagePreview(null); clearErrors();
        setUnitIndex(0); setPreviewTags([]); setUnitPreviews({});
        const makati = (safeBranches || []).map(b => (typeof b === 'object' ? b?.name : b)).find(name => String(name || '').toLowerCase() === 'makati');
        setData('branch', makati || 'Makati');
        setIsModalOpen(true);
    };

    useEffect(() => {
        if (!canManageAssets || openAddQueryHandledRef.current) return;

        const url = new URL(window.location.href);
        if (url.searchParams.get('openAdd') !== '1') return;

        openAddQueryHandledRef.current = true;
        url.searchParams.delete('openAdd');
        window.history.replaceState(window.history.state, '', `${url.pathname}${url.search}${url.hash}`);
        openAddModal();
    });

    const closeModal = () => {
        setIsModalOpen(false);
        setImagePreview(null);
        setUnitIndex(0);
        setPreviewTags([]);
        setUnitPreviews({});
        reset();
        setActiveTab('overview');
    };

    // Keep the tag in step with the branch while adding a new asset.
    const qtyNumber = Math.min(50, Math.max(1, parseInt(data.qty, 10) || 1));
    const isMulti = !isEditMode && qtyNumber >= 2;
    useEffect(() => {
        if (!isModalOpen || isEditMode) return undefined;
        if (!data.branch) {
            setPreviewTags([]);
            setData('asset_tag', '');
            clearErrors('asset_tag');
            return undefined;
        }
        let cancelled = false;
        clearErrors('asset_tag');
        fetch(route('admin.assets.next-tag', { branch: data.branch, count: qtyNumber }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(response => {
                if (!response.ok) throw new Error('Unable to load the asset tag preview.');
                return response.json();
            })
            .then(result => {
                if (cancelled) return;
                const tags = Array.isArray(result.tags) ? result.tags : [];
                setPreviewTags(tags);
                setData('asset_tag', tags[0] || '');
                if (!tags.length) setError('asset_tag', 'A tag could not be generated for this branch.');
            })
            .catch(error => {
                if (cancelled) return;
                console.error('Unable to load the asset tag preview.', error);
                setPreviewTags([]);
                setData('asset_tag', '');
                setError('asset_tag', 'Unable to load the asset tag preview. Please try again.');
            });
        return () => { cancelled = true; };
    }, [isModalOpen, isEditMode, data.branch, qtyNumber]);

    // Keep one details block per unit while the quantity is 2 or more. New units start as copies of unit 1 (serial left blank).
    useEffect(() => {
        if (!isModalOpen || isEditMode) return;
        if (qtyNumber < 2) {
            const [firstUnit] = data.units || [];
            if (firstUnit) {
                // Back to a single asset: keep what was typed for the first tag.
                setData({
                    ...data,
                    serial_no: firstUnit.serial_no || '', model_no: firstUnit.model_no || '', color: firstUnit.color || '',
                    remarks: firstUnit.remarks || '', condition: firstUnit.condition || 'Good', image: firstUnit.image || null,
                    units: [],
                });
                setImagePreview(unitPreviews[0] || null);
            }
            setUnitIndex(0);
            return;
        }
        const current = data.units || [];
        if (current.length === qtyNumber) return;
        const first = current[0] || { serial_no: data.serial_no || '', model_no: data.model_no || '', color: data.color || '', remarks: data.remarks || '', condition: data.condition || 'Good', image: data.image || null };
        setData('units', Array.from({ length: qtyNumber }, (_, i) => current[i] || (i === 0 ? first : { ...first, serial_no: '', image: null })));
        if (!current.length && imagePreview) setUnitPreviews(previews => ({ ...previews, 0: imagePreview }));
        setUnitIndex(index => Math.min(index, qtyNumber - 1));
    }, [qtyNumber, isModalOpen, isEditMode]);

    const unitValue = (field, fallback = '') => (isMulti ? (data.units?.[unitIndex]?.[field] ?? fallback) : (data[field] ?? fallback));
    const setUnitValue = (field, value) => {
        if (isMulti) setData('units', (data.units || []).map((unit, i) => (i === unitIndex ? { ...unit, [field]: value } : unit)));
        else setData(field, value);
    };
    const openViewModal = (asset) => {
        setViewingAsset(asset);
        setAssetPhotoLoadFailed(false);
        setIsAssetPhotoExpanded(false);
        setIsViewModalOpen(true);
    };
    const closeViewModal = () => {
        setIsViewModalOpen(false);
        setIsAssetPhotoExpanded(false);
        setTimeout(() => setViewingAsset(null), 300);
    };
    const closeTransferModal = () => {
        setIsTransferModalOpen(false);
        setSharedEmployeeSearch('');
        setIsSharedEmployeeDropdownOpen(false);
        reset();
    };
    const closeAccountabilityModal = () => { setIsAccountabilityModalOpen(false); setSelectedAssetForAccountability(null); };
    const openAccountabilityModal = (asset) => { setSelectedAssetForAccountability(asset); setIsAccountabilityModalOpen(true); };

    const openEditModal = (asset) => {
        setIsEditMode(true); clearErrors();
        setData({ 
            ...asset, supplier_id: asset?.supplier_id || '', user_id: asset?.user_id || '', branch: getBranchValue(asset?.branch), image: null 
        });
        setImagePreview(assetPhotoUrl(asset));
        setIsModalOpen(true);
    };

    const openTransferModal = (asset) => {
        clearErrors();
        const existingIds = asset?.accountableUsers?.map(user => Number(user.id)) || (asset?.user_id ? [Number(asset.user_id)] : []);
        const type = asset?.accountability_type === 'shared' ? 'shared' : 'personal';
        transferScopeRef.current = null;
        setData({ ...asset, user_id: type === 'personal' ? (asset?.user_id || '') : '', user_ids: existingIds, team_leader_id: asset?.accountableUsers?.find(user => user.pivot?.is_team_leader)?.id || (type === 'personal' ? existingIds[0] || '' : ''), accountability_type: type, assigned_personnel: '', department: asset?.department || '', branch: getBranchValue(asset?.branch), area: asset?.area || '', asset_status: 'Assigned', supplier_id: asset?.supplier_id || '' });
        setUserSearchTerm('');
        setSharedEmployeeSearch('');
        setIsSharedEmployeeDropdownOpen(false);
        setIsTransferModalOpen(true);
    };

    const handleTransferSubmit = (e) => {
        e.preventDefault();
        const ids = data.accountability_type === 'shared'
            ? [...new Set([...(data.user_ids || []).map(Number), ...(data.team_leader_id ? [Number(data.team_leader_id)] : [])])]
            : [data.user_id].filter(Boolean);
        router.post(route('admin.assets.accountability', data.id), { type: data.accountability_type, user_ids: ids, team_leader_id: data.accountability_type === 'shared' ? data.team_leader_id : data.user_id, branch: data.branch, department: data.department, area: data.area }, { preserveScroll: true, onSuccess: () => closeTransferModal() });
    };

    const unassignTransferAsset = () => {
        if (!data.id) return;
        router.post(route('admin.assets.accountability', data.id), { type: 'personal', user_ids: [], team_leader_id: null, branch: data.branch, department: data.department, area: data.area }, { preserveScroll: true, onSuccess: () => closeTransferModal() });
    };
    
    const handleSubmit = (e) => { 
        e.preventDefault(); 
        
        if (data.purchase_date && data.warranty_expiration) {
            const pDate = new Date(data.purchase_date);
            const wDate = new Date(data.warranty_expiration);
            if (wDate < pDate) {
                setError('warranty_expiration', 'Warranty cannot be earlier than purchase date.');
                return;
            }
        }
        clearErrors('warranty_expiration');

        if (isEditMode) {
            router.post(route('admin.assets.update', data.id), { _method: 'put', ...data }, { forceFormData: true, onSuccess: () => closeModal() });
        } else {
            transform(payload => ({ ...payload, asset_tag: '', qty: qtyNumber, units: isMulti ? payload.units : [] }));
            post(route('admin.assets.store'), { forceFormData: true, onSuccess: () => closeModal() });
        }
    };
    
    const handleArchive = (id) => {
        triggerConfirm(
            'Archive Asset',
            'Move this asset to Archived Assets? It will no longer appear in the overview.',
            () => router.post(route('admin.assets.archive', id), {}, { preserveScroll: true }),
            'warning'
        );
    };

    const openImportModal = () => { setImportFile(null); setImportError(''); setImportFallbackBranch(''); setIsImportModalOpen(true); };
    const closeImportModal = () => { setIsImportModalOpen(false); setImportFile(null); setImportError(''); setImportFallbackBranch(''); setIsUploading(false); };

    const loadSavedImports = async (page = savedImportsPage) => {
        const requestedPage = Math.max(1, Number(page) || 1);
        setSavedImportsLoading(true);
        try {
            const response = await fetch(`${route('admin.assets.import-batches')}?page=${requestedPage}`, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!response.ok) throw new Error('Unable to load saved imports.');
            const payload = await response.json();
            setSavedImports(Array.isArray(payload?.data) ? payload.data : []);
            setSavedImportsPage(Number(payload?.current_page) || requestedPage);
            setSavedImportsLastPage(Math.max(1, Number(payload?.last_page) || 1));
            setSavedImportsTotal(Number(payload?.total) || 0);
        } catch (error) {
            setAlertDialog({ isOpen: true, title: 'Saved Imports', message: error.message, type: 'error' });
        } finally {
            setSavedImportsLoading(false);
        }
    };

    const openSavedImports = () => {
        setIsSavedImportsOpen(true);
        loadSavedImports(1);
    };

    const requestImportDelete = (batch) => {
        setImportDeleteConfirmation({ stage: 1, batch });
    };

    const closeImportDeleteConfirmation = () => {
        if (!isReversingImport) setImportDeleteConfirmation({ stage: 0, batch: null });
    };

    const confirmImportDelete = () => {
        const batch = importDeleteConfirmation.batch;
        if (!batch || isReversingImport) return;

        router.post(route('admin.assets.import-batches.reverse', batch.id), {}, {
            preserveScroll: true,
            onStart: () => setIsReversingImport(true),
            onSuccess: () => {
                closeImportDeleteConfirmation();
                loadSavedImports(savedImportsPage);
                setAlertDialog({ isOpen: true, title: 'Import Changes Deleted', message: 'Assets created by this import were removed and updated assets were restored. The workbook was archived to OneDrive and remains available in Saved Imports.', type: 'success' });
            },
            onError: errors => {
                closeImportDeleteConfirmation();
                setAlertDialog({ isOpen: true, title: 'Delete Blocked', message: errors?.message || errors?.batch || 'The import could not be undone because an affected asset changed.', type: 'error' });
            },
            onFinish: () => setIsReversingImport(false),
        });
    };

    const handleImportSubmit = (e) => {
        e.preventDefault();
        setImportError('');
        if (!importFile) {
            setAlertDialog({ isOpen: true, title: 'Upload Required', message: 'Please select a file to upload first.', type: 'error' });
            return;
        }

        const proceedWithImport = () => {
            setIsUploading(true);
            const formData = new FormData();
            formData.append('file', importFile);
            if (importFallbackBranch) formData.append('fallback_branch', importFallbackBranch);

            const uploadTimeout = setTimeout(() => { setIsUploading(false); }, 10000);

            router.post(route('admin.assets.import-workbook'), formData, {
                forceFormData: true, preserveScroll: true,
                onSuccess: (page) => {
                    clearTimeout(uploadTimeout);
                    closeImportModal();
                    setAlertDialog({ isOpen: true, title: 'Import Complete', message: page?.props?.flash?.success || 'Your assets have been successfully imported!', type: 'success' });
                },
                onError: (err) => { clearTimeout(uploadTimeout); setImportError(err.file || "Import failed."); setIsUploading(false); },
                onFinish: () => { clearTimeout(uploadTimeout); setIsUploading(false); }
            });
        };

        // Only do CSV duplicate check for CSV files - xlsx is binary and will corrupt
        const fileName = importFile.name.toLowerCase();
        const isCSV = fileName.endsWith('.csv') || fileName.endsWith('.txt');

        if (isCSV) {
            const reader = new FileReader();
            reader.onload = (event) => {
                try {
                    const text = event.target.result;
                    const lines = text.split(/\r?\n/).filter(line => line.trim() !== '');

                    if (lines.length > 1) {
                        const parseCSVLine = (line) => {
                            const result = [];
                            let cur = '';
                            let inQuotes = false;
                            for (let i = 0; i < line.length; i++) {
                                if (line[i] === '"') inQuotes = !inQuotes;
                                else if (line[i] === ',' && !inQuotes) { result.push(cur.trim()); cur = ''; }
                                else cur += line[i];
                            }
                            result.push(cur.trim());
                            return result;
                        };

                        const headers = parseCSVLine(lines[0]).map(h => h.toLowerCase().replace(/^"|"$/g, ''));
                        const tagIndex = headers.findIndex(h => h === 'asset tag' || h === 'assettag');

                        if (tagIndex !== -1) {
                            let duplicateCount = 0;
                            const existingTags = safeAssets.map(a => getSafeStr(a.asset_tag)).filter(Boolean);

                            for (let i = 1; i < lines.length; i++) {
                                const cols = parseCSVLine(lines[i]);
                                if (cols.length > tagIndex) {
                                    const tagVal = getSafeStr(cols[tagIndex].replace(/^"|"$/g, ''));
                                    if (tagVal && existingTags.includes(tagVal)) {
                                        duplicateCount++;
                                    }
                                }
                            }

                            if (duplicateCount > 0) {
                                triggerConfirm(
                                    'Duplicate Assets Detected',
                                    `Warning: ${duplicateCount} duplicate asset(s) were found in your import file. Proceeding will update the existing records instead of creating new ones. Do you wish to continue?`,
                                    () => proceedWithImport(),
                                    'danger'
                                );
                                return;
                            }
                        }
                    }
                    proceedWithImport();
                } catch (err) {
                    proceedWithImport();
                }
            };
            reader.onerror = () => proceedWithImport();
            reader.readAsText(importFile);
        } else {
            // For xlsx/xls files, skip text parsing and proceed directly
            proceedWithImport();
        }
    };

    // Asset Excel exports only the rows ticked in the table. The overview popup lists them before downloading.
    const exportAssets = useMemo(() => safeAssets.filter(asset => selectedAssets.includes(asset.id)), [safeAssets, selectedAssets]);

    const handlePdfOutput = () => {
        if (exportAssets.length === 0) {
            setAlertDialog({ isOpen: true, title: 'Nothing Selected', message: 'Tick the rows you want in the Excel file first (or use Select All).', type: 'error' });
            return;
        }
        setIsExportOverviewOpen(true);
    };

    // A normal form POST (not fetch), so the browser handles the file download itself, and a large selection
    // never hits URL length limits.
    const handleDownloadExcel = () => {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = route('admin.assets.export-excel');
        form.style.display = 'none';
        const field = (name, value) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        };
        field('_token', document.querySelector('meta[name="csrf-token"]')?.content || '');
        exportAssets.forEach(asset => field('ids[]', asset.id));
        document.body.appendChild(form);
        form.submit();
        setTimeout(() => form.remove(), 2000);
        setIsExportOverviewOpen(false);
    };
    const handleExport = () => {
        if (displayedAssets.length === 0) {
            setAlertDialog({ isOpen: true, title: 'Export Failed', message: 'No assets found for the current view.', type: 'error' });
            return;
        }
        
        const headers = [
            'Asset Name', 'Asset Tag', 'Serial No.', 'Model No.', 'Color', 'Category', 'Status', 'Condition', 'Assigned Personnel', 
            'Department', 'Branch', 'Area', 'Supplier', 'Purchased Date', 'Warranty Exp.', 'Depreciation (Months)', 'Qty', 'Unit Value', 'Total Value',
            'Acc. Depreciation', 'Current Book Value'
        ];
        const csvRows = [headers.join(',')];
        displayedAssets.forEach(asset => {
            if (!asset) return;
            const personnel = asset?.user?.name ? asset.user.name : (asset?.assigned_personnel || '-');
            const branch = getBranchValue(asset?.branch) || '-';
            const depData = getDepreciationData(asset);
            const escapeCSV = (val) => `"${String(val || '').replace(/"/g, '""')}"`;
            const row = [
                escapeCSV(asset?.name), escapeCSV(asset?.asset_tag), escapeCSV(asset?.serial_no), escapeCSV(asset?.model_no),
                escapeCSV(asset?.color), escapeCSV(asset?.category), escapeCSV(asset?.asset_status || 'New'), escapeCSV(asset?.condition || 'Good'),
                escapeCSV(personnel), escapeCSV(asset?.department), escapeCSV(branch), escapeCSV(asset?.area),
                escapeCSV(asset?.supplier_name), escapeCSV(safeFormatDate(asset?.purchase_date)), escapeCSV(safeFormatDate(asset?.warranty_expiration)),
                escapeCSV(calculateDepreciationMonths(asset?.purchase_date)), asset?.qty || 1, asset?.unit_value || 0, asset?.total_value || (asset?.unit_value * (asset?.qty || 1)) || 0,
                depData.accumulated.toFixed(2), depData.current.toFixed(2)      
            ];
            csvRows.push(row.join(','));
        });
        const csvBlob = new Blob(["\uFEFF" + csvRows.join('\n')], { type: 'text/csv;charset=utf-8;' });
        const link = document.createElement("a");
        link.href = URL.createObjectURL(csvBlob);
        link.setAttribute("download", `Filtered_Assets_Export_${new Date().toISOString().split('T')[0]}.csv`);
        document.body.appendChild(link); link.click(); document.body.removeChild(link);

        if (canManageAssets) {
            try {
                router.post(route('admin.assets.log-export'), {}, { preserveScroll: true, preserveState: true });
            } catch (e) { console.log('Export logged locally'); }
        }
    };

    const viewingAssetPhoto = viewingAsset ? assetPhotoUrl(viewingAsset) : null;
    const isInlineAddMode = activeTab === 'addAsset' && isModalOpen && !isEditMode;
    const displayedAssetLinks = assetLinks.map(link => {
        if (!isInlineAddMode || !['Asset Overview', 'Add Asset'].includes(link.label)) return link;
        return { ...link, active: link.label === 'Add Asset' };
    });

    useEffect(() => {
        if (isModalOpen && !isEditMode) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }
    }, [isModalOpen, isEditMode]);

    const AssetFormWrapper = isEditMode ? Modal : 'section';
    const assetFormWrapperProps = isEditMode
        ? { show: true, onClose: closeModal, maxWidth: '5xl' }
        : {
            ref: assetFormRef,
            className: 'max-w-[100rem] mx-auto sm:px-6 lg:px-8 mt-0 mb-6 bg-white rounded-xl shadow-sm border border-gray-200',
        };

    if (!isAllowedToView) {
        return (
            <SidebarLayout activeModule="Assets" sidebarLinks={displayedAssetLinks} activeSidebarLinkLabel={isInlineAddMode ? 'Add Asset' : null}>
                <div className="flex justify-center items-center h-full pt-32">
                    <div className="bg-red-50 text-red-700 p-8 rounded-lg shadow-sm font-bold text-center max-w-lg">
                        <svg className="w-12 h-12 text-red-500 mx-auto mb-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                        </svg>
                        <p className="text-lg mb-4">You do not have permission to view the Asset Management module.</p>
                    </div>
                </div>
            </SidebarLayout>
        );
    }

    return (
        <SidebarLayout 
            activeModule="Assets" 
            sidebarLinks={displayedAssetLinks}
            activeSidebarLinkLabel={isInlineAddMode ? 'Add Asset' : null}
            onTriggerAddModal={canManageAssets ? openAddModal : null} 
            header={
                <div className="flex flex-col 2xl:flex-row justify-between items-start 2xl:items-center w-full gap-4">
                    <h2 className="font-semibold text-xl text-gray-800 leading-tight">
                        {canManageAssets ? 'Asset Management' : 'My Accountability'}
                        {!canManageAssets && <span className="text-xs ml-2 bg-indigo-100 text-indigo-800 px-2 py-1 rounded-full uppercase tracking-wider">{userDepartment || 'Department'} View</span>}
                    </h2>
                    
                    <div className="flex flex-col lg:flex-row items-center gap-3 w-full xl:w-auto">
                        <div className="flex flex-col sm:flex-row gap-2 w-full lg:w-auto mt-2 sm:mt-0 relative">
                            {canManageAssets && (
                                <>
                                    <a href={route('admin.assets.template')} download="Asset_Template.xlsx" className="inline-flex items-center px-4 py-2 bg-white border border-gray-200 rounded-md font-bold text-[10px] text-gray-700 uppercase tracking-widest shadow-sm hover:bg-gray-50 focus:outline-none transition ease-in-out duration-150 justify-center gap-2 whitespace-nowrap">
                                        <svg className="w-4 h-4 text-indigo-300" fill="currentColor" viewBox="0 0 20 20"><path fillRule="evenodd" d="M4 4a2 2 0 012-2h4.586A2 2 0 0112 2.586L15.414 6A2 2 0 0116 7.414V16a2 2 0 01-2 2H6a2 2 0 01-2-2V4zm2 6a1 1 0 011-1h6a1 1 0 110 2H7a1 1 0 01-1-1zm1 3a1 1 0 100 2h6a1 1 0 110 2H7z" clipRule="evenodd" /></svg>
                                        Download Template
                                    </a>
                                    <button onClick={openImportModal} className="inline-flex items-center px-4 py-2 bg-white border border-emerald-300 rounded-md font-bold text-[10px] text-emerald-700 uppercase tracking-widest shadow-sm hover:bg-emerald-50 focus:outline-none transition ease-in-out duration-150 justify-center gap-2 whitespace-nowrap">
                                        <svg className="w-4 h-4 text-yellow-400" fill="currentColor" viewBox="0 0 20 20"><path d="M2 6a2 2 0 012-2h5l2 2h5a2 2 0 012 2v6a2 2 0 01-2 2H4a2 2 0 01-2-2V6z" /></svg>
                                        Import Assets
                                    </button>
                                    <button onClick={openSavedImports} className="inline-flex items-center px-4 py-2 bg-white border border-indigo-300 rounded-md font-bold text-[10px] text-indigo-700 uppercase tracking-widest shadow-sm hover:bg-indigo-50 focus:outline-none transition ease-in-out duration-150 justify-center gap-2 whitespace-nowrap">
                                        Saved Imports
                                    </button>
                                </>
                            )}
                        </div>
                    </div>
                </div>
            }
        >
            <Head title={canManageAssets ? "Asset Management" : "My Accountability"} />
            <div className={`${activeTab === 'addAsset' ? 'pt-2 pb-0' : 'pt-2 pb-6 sm:pb-12'}`}>
                <div className="max-w-[100rem] mx-auto sm:px-6 lg:px-8">

                    {activeTab !== 'addAsset' && (
                        <div className="bg-white rounded-xl shadow-sm border border-gray-200 mb-6 overflow-visible">
                            <div className="flex items-center gap-2 px-4 pt-3 border-b border-gray-200" role="tablist" aria-label="Asset views">
                                <button type="button" role="tab" aria-selected={activeTab === 'overview'} onClick={() => { closeModal(); setCurrentPage(1); }} className={`px-4 py-2 rounded-t-lg text-xs font-black uppercase tracking-wider transition border-b-2 ${activeTab === 'overview' ? 'bg-indigo-50 text-indigo-700 border-indigo-600' : 'text-gray-500 border-transparent hover:bg-gray-50'}`}>Overview</button>
                                <button type="button" role="tab" aria-selected={activeTab === 'assetList'} onClick={() => { closeModal(); setActiveTab('assetList'); setCurrentPage(1); }} className={`px-4 py-2 rounded-t-lg text-xs font-black uppercase tracking-wider transition border-b-2 ${activeTab === 'assetList' ? 'bg-indigo-50 text-indigo-700 border-indigo-600' : 'text-gray-500 border-transparent hover:bg-gray-50'}`}>Asset List</button>
                                {canHandleStaffRequests && (
                                    <button type="button" role="tab" aria-selected={activeTab === 'staffRequests'} onClick={() => { closeModal(); setActiveTab('staffRequests'); }} className={`px-4 py-2 rounded-t-lg text-xs font-black uppercase tracking-wider transition border-b-2 inline-flex items-center gap-2 ${activeTab === 'staffRequests' ? 'bg-indigo-50 text-indigo-700 border-indigo-600' : 'text-gray-500 border-transparent hover:bg-gray-50'}`}>
                                        Staff Requests
                                        {openStaffRequestCount > 0 && <span className="min-w-[1.25rem] px-1.5 py-0.5 rounded-full bg-amber-500 text-white text-[10px] leading-none">{openStaffRequestCount}</span>}
                                    </button>
                                )}
                            </div>
                            <div className="p-4">
                                {activeTab === 'overview' && renderFilterPanel()}
                                {activeTab === 'assetList' && renderFilterPanel()}
                                {activeTab === 'staffRequests' && canHandleStaffRequests && (
                                    <AssetStaffRequests conditionOptions={assetOptions?.conditions || []} canConfirmDirectly={canRecordPaperAcknowledgment} />
                                )}
                            </div>
                        </div>
                    )}

                    {activeTab === 'overview' && <>
                    <div className="grid gap-6 mb-6" style={{ gridTemplateColumns: 'repeat(auto-fit, minmax(min(100%, 280px), 1fr))' }}>
                        <div className="bg-white rounded-xl shadow-sm border border-gray-100 p-6 flex flex-wrap items-center gap-4 min-w-0">
                            <div className="flex-shrink-0 w-12 h-12 rounded-lg bg-indigo-50 flex items-center justify-center text-indigo-600"><svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" /></svg></div>
                            <div className="min-w-0"><p className="text-[11px] font-black text-gray-500 uppercase tracking-tighter break-words">Total Assets</p><p className="text-2xl font-black text-gray-900 break-words">{stats.totalItems}</p></div>
                        </div>
                        <div className="bg-white rounded-xl shadow-sm border border-emerald-50 p-6 flex flex-wrap items-center gap-4 min-w-0">
                            <div className="flex-shrink-0 w-12 h-12 rounded-lg bg-emerald-50 flex items-center justify-center text-emerald-600"><svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg></div>
                            <div><p className="text-[11px] font-black text-gray-500 uppercase tracking-tighter">Original Value</p><p className="text-xl font-black text-gray-900">₱ {stats.totalValue.toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits: 0})}</p></div>
                        </div>

                        <div className="bg-white rounded-xl shadow-sm border border-red-100 p-6 flex flex-wrap items-center gap-4 relative overflow-hidden min-w-0">
                            <div className="flex-shrink-0 w-12 h-12 rounded-lg bg-red-50 flex items-center justify-center text-red-600">
                                <svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M13 17h8m0 0V9m0 8l-8-8-4 4-6-6" /></svg>
                            </div>
                            <div className="z-10 min-w-0">
                                <p className="text-[11px] font-black text-gray-500 uppercase tracking-tighter">Acc. Depreciation</p>
                                <p className="text-xl font-black text-gray-900">₱ {stats.totalAccumulatedDepreciation.toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits: 0})}</p>
                            </div>
                        </div>
                        
                        <div className="bg-white rounded-xl shadow-sm border border-emerald-300 p-6 flex flex-wrap items-center gap-4 relative overflow-hidden min-w-0">
                            <div className="absolute -right-4 -top-4 w-16 h-16 bg-emerald-50 rounded-full opacity-50"></div>
                            <div className="flex-shrink-0 w-12 h-12 rounded-lg bg-emerald-50 flex items-center justify-center text-emerald-600"><svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6" /></svg></div>
                            <div className="z-10"><p className="text-[11px] font-black text-emerald-600 uppercase tracking-tighter">Current Book Value</p><p className="text-xl font-black text-gray-900">₱ {stats.totalCurrentValue.toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits: 0})}</p></div>
                        </div>

                        <div className="bg-white rounded-xl shadow-sm border border-gray-100 p-6 flex flex-wrap items-center gap-4 min-w-0">
                            <div className="flex-shrink-0 w-12 h-12 rounded-lg bg-blue-50 flex items-center justify-center text-blue-600"><svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 20h5v-2a3 3 0 00-5.856-1.487M15 10a3 3 0 11-6 0 3 3 0 016 0zM16 16a5 5 0 10-10 0" /></svg></div>
                            <div className="min-w-0"><p className="text-[11px] font-black text-gray-500 uppercase tracking-tighter break-words">Assigned Personnel</p><p className="text-2xl font-black text-gray-900 break-words">{stats.assignedCount}</p></div>
                        </div>
                        <div className="bg-white rounded-xl shadow-sm border border-gray-100 p-6 flex flex-col justify-center relative min-w-0">
                            <div className="flex flex-wrap items-center gap-4 mb-3">
                                <div className="flex-shrink-0 w-12 h-12 rounded-lg bg-red-50 flex items-center justify-center text-red-600"><svg className="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg></div>
                                <div className="min-w-0"><p className="text-[11px] font-black text-gray-500 uppercase tracking-tighter break-words">Needs Action</p><p className="text-2xl font-black text-gray-900 break-words">{stats.needsMaintenance}</p></div>
                            </div>
                            <div className="flex gap-3 text-[9px] font-black uppercase tracking-widest border-t border-gray-50 pt-2">
                                <span className="text-red-500">Broken: {stats.conditionBreakdown?.['Broken'] || 0}</span>
                                <span className="text-yellow-600">Repair: {stats.conditionBreakdown?.['For Repair'] || 0}</span>
                            </div>
                        </div>
                    </div>

                    <div className="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-8">
                        <div className="lg:col-span-2 bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                            <h3 className="text-sm font-black text-gray-400 uppercase tracking-wider mb-4 border-b border-gray-50 pb-2">
                                {filterBranch ? `${filterBranch} Summary` : "Assets & Current Value Per Branch"} 
                                {dateRangeType !== 'All Time' && <span className="text-indigo-500 ml-1">({dateRangeType})</span>}
                            </h3>
                            <div className="grid grid-cols-2 md:grid-cols-3 gap-4">
                                {Object.entries(stats.branchBreakdown).map(([branch, itemData]) => (
                                    <div key={branch} className="bg-gray-50 rounded-lg p-4 border border-gray-100 relative overflow-hidden">
                                        <div className="flex items-center gap-2 mb-2">
                                            <span className="font-bold text-gray-700 text-sm truncate">{branch}</span>
                                        </div>
                                        <div className="flex justify-between items-end mt-1">
                                            <div><span className="text-xs text-gray-500">Items: </span><span className="font-bold text-gray-900">{itemData.items}</span></div>
                                            <div className="text-right">
                                                <span className="block text-[9px] text-gray-400 uppercase font-bold">Orig: ₱{itemData.value.toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits:0})}</span>
                                                <span className="font-bold text-emerald-600 text-sm leading-none">₱{itemData.currentValue.toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits:0})}</span>
                                            </div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="bg-white rounded-xl shadow-sm border border-gray-100 p-6">
                            <h3 className="text-sm font-black text-gray-400 uppercase tracking-wider mb-4 border-b border-gray-50 pb-2">Condition Tracker</h3>
                            <div className="space-y-4">
                                {Object.entries(stats.conditionBreakdown).map(([cond, count]) => {
                                    const percent = stats.totalItems > 0 ? Math.round((count / stats.totalItems) * 100) : 0;
                                    const colorClass = cond === 'Good' ? 'bg-emerald-500' : cond === 'Broken' ? 'bg-red-500' : cond === 'For Repair' ? 'bg-yellow-500' : 'bg-gray-500';
                                    return (
                                        <div key={cond} className="relative">
                                            <div className="flex justify-between text-xs mb-1">
                                                <span className="font-bold text-gray-700">{cond}</span>
                                                <span className="font-bold text-gray-700">{count} <span className="text-gray-400">({percent}%)</span></span>
                                            </div>
                                            <div className="w-full bg-gray-100 rounded-full h-2"><div className={`${colorClass} h-2 rounded-full`} style={{ width: `${percent}%` }}></div></div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    </div>
                    </>}

                    {activeTab === 'assetList' && <>
                    <div className="flex items-center gap-3 mb-6 mt-2 border-b border-gray-200 pb-4">
                        {!isAudit && (
                            <>
                                <button type="button" onClick={handleToggleSelectAll} className="text-xs font-black uppercase tracking-wider text-indigo-600 hover:text-indigo-800 bg-indigo-50 px-4 py-2 rounded shadow-sm border border-indigo-200">
                                    {selectedAssets.length > 0 ? 'Deselect All' : 'Select All'}
                                </button>
                                <button
                                    type="button"
                                    onClick={handlePdfOutput}
                                    title={selectedAssets.length === 0 ? 'Tick rows first' : 'Export the ticked rows to Excel'}
                                    className={`flex items-center gap-2 text-xs font-black uppercase tracking-wider px-4 py-2 rounded shadow-sm border ${selectedAssets.length === 0 ? 'bg-gray-50 text-gray-400 border-gray-200 cursor-not-allowed' : 'bg-emerald-600 text-white border-emerald-700 hover:bg-emerald-700'}`}
                                >
                                    <svg className="w-4 h-4" fill="currentColor" viewBox="0 0 20 20"><path fillRule="evenodd" d="M3 17a1 1 0 011-1h12a1 1 0 110 2H4a1 1 0 01-1-1zm3.293-7.707a1 1 0 011.414 0L9 10.586V3a1 1 0 112 0v7.586l1.293-1.293a1 1 0 111.414 1.414l-3 3a1 1 0 01-1.414 0l-3-3a1 1 0 010-1.414z" clipRule="evenodd" /></svg>
                                    Asset Excel{selectedAssets.length > 0 ? ` (${selectedAssets.length})` : ''}
                                </button>
                                
                                {selectedAssets.length > 0 && (
                                    <button 
                                        type="button" 
                                        onClick={() => setShowOnlySelected(!showOnlySelected)} 
                                        className={`ml-auto text-xs font-black uppercase tracking-wider px-5 py-2 rounded-lg shadow-sm border transition-all ${
                                            showOnlySelected 
                                            ? 'bg-emerald-600 text-white border-emerald-700 hover:bg-emerald-700' 
                                            : 'bg-emerald-50 text-emerald-800 border-emerald-200 hover:bg-emerald-100'
                                        }`}
                                    >
                                        {showOnlySelected ? 'Show All Assets' : `Isolate Selected (${selectedAssets.length})`}
                                    </button>
                                )}
                            </>
                        )}
                    </div>

                    {!isAudit && selectedAssets.length > 0 && (
                        <div className="bg-indigo-50 border border-indigo-200 rounded-lg p-3 mb-6 flex justify-between items-center animate-fade-in-down">
                            <div className="flex items-center gap-4"><span className="font-bold text-indigo-800 text-sm px-2">{selectedAssets.length} asset(s) selected</span><div className="h-6 w-px bg-indigo-200"></div><div className="flex gap-2"><PrimaryButton onClick={openBulkTransferModal} className="bg-indigo-600 hover:bg-indigo-700 !py-1.5 !px-3 text-xs">Bulk Transfer</PrimaryButton><SecondaryButton onClick={handleUnassign} className="!border-amber-200 !text-amber-700 hover:!bg-amber-50 !py-1.5 !px-3 text-xs font-bold">Unassign Selected</SecondaryButton>{canArchiveAssets && <SecondaryButton onClick={handleBulkArchive} className="!border-amber-200 !text-amber-700 hover:!bg-amber-50 !py-1.5 !px-3 text-xs font-bold">Archive Selected</SecondaryButton>}{canRecordPaperAcknowledgment && <SecondaryButton onClick={handleBulkPaperAcknowledgment} className="!border-emerald-200 !text-emerald-700 hover:!bg-emerald-50 !py-1.5 !px-3 text-xs font-bold">Mark Paper Acknowledged</SecondaryButton>}</div></div>
                            <button onClick={handleDeselectAll} className="text-sm text-indigo-400 hover:text-indigo-600 font-medium px-2">Clear Selection</button>
                        </div>
                    )}

                    {/* 🟢 FIXED-HEIGHT SCROLLABLE TABLE CONTAINER */}
                    <div className="bg-white rounded-lg shadow border border-gray-200 w-full flex flex-col mb-6 overflow-hidden">
                        <div className="overflow-auto max-h-[550px] w-full relative">
                            <table className="min-w-full table-auto divide-y divide-gray-200 relative">
                                <thead className="bg-gray-100 sticky top-0 z-20 shadow-sm border-b border-gray-200">
                                    <tr>
                                        {canManageAssets && (
                                            <th className="px-4 py-4 text-center w-6 whitespace-nowrap border-r border-gray-200"><input type="checkbox" className="rounded border-gray-300 text-indigo-600 shadow-sm h-4 w-4" checked={paginatedAssets.length > 0 && paginatedAssets.every(asset => selectedAssets.includes(asset.id))} onChange={(e) => e.target.checked ? handleSelectVisible() : paginatedAssets.forEach(asset => setSelectedAssets(prev => prev.filter(id => id !== asset.id)))} /></th>
                                        )}
                                        <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap pl-4">Asset Name</th>
                                        {visibleColumns.assetTag && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Asset Tag</th>}
                                        {visibleColumns.serialNo && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Serial No.</th>}
                                        {visibleColumns.modelNo && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Model No.</th>}
                                        {visibleColumns.color && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Color</th>}
                                        {visibleColumns.category && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Category</th>}
                                        {visibleColumns.status && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Status</th>}
                                        {visibleColumns.condition && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Condition</th>}
                                        {visibleColumns.assignedPersonnel && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Assigned Personnel</th>}
                                        {visibleColumns.acknowledgment && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Acknowledgment</th>}
                                        {visibleColumns.department && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Department</th>}
                                        {visibleColumns.branch && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Branch</th>}
                                        {visibleColumns.area && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Area</th>}
                                        {visibleColumns.supplier && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Supplier</th>}
                                        {visibleColumns.purchasedDate && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Purchased</th>}
                                        {visibleColumns.warrantyExp && <th className="px-4 py-4 text-left text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Warranty</th>}
                                        {visibleColumns.depreciationMonths && <th className="px-4 py-4 text-center text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Depreciation (Months)</th>}
                                        {visibleColumns.qty && <th className="px-4 py-4 text-center text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Qty</th>}
                                        {visibleColumns.unitValue && <th className="px-4 py-4 text-right text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Unit Value</th>}
                                        {visibleColumns.totalValue && <th className="px-4 py-4 text-right text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap">Total Value</th>}
                                        
                                        {visibleColumns.depreciation && <th className="px-4 py-4 text-right text-xs font-black text-red-500 uppercase tracking-tighter whitespace-nowrap">Acc. Depreciation</th>}
                                        {visibleColumns.currentValue && <th className="px-4 py-4 text-right text-xs font-black text-emerald-600 uppercase tracking-tighter whitespace-nowrap bg-emerald-50 pr-4">Current Book Value</th>}

                                        {canManageAssets && (
                                            <th className="px-6 py-4 text-right text-xs font-black text-gray-500 uppercase tracking-tighter whitespace-nowrap bg-gray-50 border-l border-gray-200">Actions</th>
                                        )}
                                    </tr>
                                </thead>
                                <tbody className="bg-white divide-y divide-gray-200">
                                    {(!Array.isArray(displayedAssets) || displayedAssets.length === 0) ? (
                                        <tr>
                                            <td colSpan="24" className="px-4 py-12 text-center">
                                                <p className="font-bold text-gray-700 text-lg mb-2">No assets found for the selected view configuration.</p>
                                            </td>
                                        </tr>
                                    ) : (
                                        paginatedAssets.map((asset, index) => {
                                            if (!asset) return null;
                                            
                                            const depData = getDepreciationData(asset);
                                            const isExpired = isWarrantyExpired(asset?.warranty_expiration);
                                            const isSelected = selectedAssets.includes(asset.id);

                                            return (
                                            <tr key={asset?.id || index} className={`hover:bg-indigo-50/50 transition-colors text-sm text-gray-800 ${isSelected ? 'bg-indigo-50 border-l-4 border-l-indigo-500' : ''}`}>
                                                
                                                {canManageAssets && (
                                                    <td className="px-4 py-4 text-center whitespace-nowrap border-r border-gray-100"><input type="checkbox" className="rounded border-gray-300 text-indigo-600 shadow-sm h-4 w-4" checked={isSelected} onChange={(e) => handleSelectOne(e, asset.id)} /></td>
                                                )}

                                                <td className="px-4 py-4 whitespace-nowrap pl-4"><button type="button" onClick={() => openViewModal(asset)} className="font-black text-indigo-700 hover:text-indigo-900 hover:underline">{asset?.name}</button></td>
                                                {visibleColumns.assetTag && <td className="px-4 py-4 font-mono whitespace-nowrap text-gray-600 font-bold">{asset?.asset_tag}</td>}
                                                {visibleColumns.serialNo && <td className="px-4 py-4 font-mono whitespace-nowrap text-gray-600 font-bold">{asset?.serial_no || '-'}</td>}
                                                {visibleColumns.modelNo && <td className="px-4 py-4 whitespace-nowrap">{asset?.model_no || '-'}</td>}
                                                {visibleColumns.color && <td className="px-4 py-4 whitespace-nowrap">{asset?.color || '-'}</td>}
                                                {visibleColumns.category && <td className="px-4 py-4 whitespace-nowrap">{asset?.category || '-'}</td>}
                                                {visibleColumns.status && <th className="px-4 py-4 font-black whitespace-nowrap text-gray-900">{asset?.asset_status || 'New'}</th>}
                                                
                                                {visibleColumns.condition && (
                                                    <td className="px-4 py-4 whitespace-nowrap">
                                                        <span className={`px-2.5 py-1 inline-flex text-[10px] font-black tracking-widest uppercase rounded border ${
                                                            asset?.condition === 'Good' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' :
                                                            asset?.condition === 'Broken' ? 'bg-red-50 text-red-700 border-red-200' :
                                                            asset?.condition === 'For Repair' ? 'bg-amber-50 text-amber-700 border-amber-200' :
                                                            asset?.condition === 'Defective' ? 'bg-orange-50 text-orange-700 border-orange-200' :
                                                            asset?.condition === 'For checking' ? 'bg-blue-50 text-blue-700 border-blue-200' :
                                                            asset?.condition === 'Missing' ? 'bg-gray-100 text-gray-700 border-gray-300' :
                                                            asset?.condition === 'Obsolete' ? 'bg-gray-200 text-gray-800 border-gray-400' :
                                                            'bg-yellow-50 text-yellow-700 border-yellow-200'
                                                        }`}>
                                                            {asset?.condition || 'Unknown'}
                                                        </span>
                                                    </td>
                                                )}

                                                {visibleColumns.assignedPersonnel && (
                                                    <td className="px-4 py-4 whitespace-nowrap font-black text-indigo-700">
                                                        {asset?.accountableUsers?.length ? (() => {
                                                            const leader = asset.accountableUsers.find(user => user.pivot?.is_team_leader) || asset.accountableUsers[0];
                                                            const others = Math.max(0, asset.accountableUsers.length - 1);
                                                            return <span title={asset.accountableUsers.map(user => user.name).join(', ')}>
                                                                {leader?.name || '-'}{asset.accountability_type === 'shared' && others > 0 ? <span className="ml-1 text-[10px] text-gray-500">+{others} shared</span> : null}
                                                            </span>;
                                                        })() : (asset?.user?.name ? <span>{asset.user.name}</span> : (asset?.assigned_personnel ? <span>{asset.assigned_personnel}</span> : <span className="text-gray-400">-</span>))}
                                                        <ClearanceBadges asset={asset} />
                                                    </td>
                                                )}
                                                {visibleColumns.acknowledgment && (
                                                    <td className="px-4 py-4 whitespace-nowrap">
                                                        <AcknowledgmentBadge status={asset?.acknowledgment_status} />
                                                    </td>
                                                )}

                                                {visibleColumns.department && <td className="px-4 py-4 whitespace-nowrap">{asset?.department || '-'}</td>}
                                                {visibleColumns.branch && <td className="px-4 py-4 whitespace-nowrap font-black text-indigo-600">{getBranchValue(asset?.branch) || '-'}</td>}
                                                {visibleColumns.area && <td className="px-4 py-4 whitespace-nowrap">{asset?.area || '-'}</td>}
                                                {visibleColumns.supplier && <td className="px-4 py-4 whitespace-nowrap">{asset?.supplier_name || '-'}</td>}

                                                {visibleColumns.purchasedDate && (
                                                    <td className="px-4 py-4 whitespace-nowrap text-gray-600">
                                                        {safeFormatDate(asset?.purchase_date)}
                                                    </td>
                                                )}

                                                {visibleColumns.warrantyExp && (
                                                    <td className="px-4 py-4 whitespace-nowrap">
                                                        <span className={`${isExpired ? 'text-red-600 font-black' : 'text-gray-600'}`}>
                                                            {safeFormatDate(asset?.warranty_expiration)}
                                                            {isExpired && <span className="ml-2 text-[10px] uppercase tracking-wider text-red-500">(Expired)</span>}
                                                        </span>
                                                    </td>
                                                )}

                                                {visibleColumns.depreciationMonths && (
                                                    <td className="px-4 py-4 whitespace-nowrap text-indigo-700 font-black text-center bg-gray-50/50">
                                                        {calculateDepreciationMonths(asset?.purchase_date)}
                                                    </td>
                                                )}

                                                {visibleColumns.qty && <td className="px-4 py-4 text-center font-black whitespace-nowrap text-gray-900">{asset?.qty || 1}</td>}

                                                {visibleColumns.unitValue && (
                                                    <td className="px-4 py-4 text-right font-black text-emerald-600 whitespace-nowrap">
                                                        ₱{parseFloat(asset?.unit_value || 0).toLocaleString('en-US', {minimumFractionDigits: 2})}
                                                    </td>
                                                )}

                                                {visibleColumns.totalValue && (
                                                    <td className="px-4 py-4 text-right font-black text-emerald-600 whitespace-nowrap">
                                                        ₱{parseFloat(asset?.total_value || (asset?.unit_value * asset?.qty) || 0).toLocaleString('en-US', {minimumFractionDigits: 2})}
                                                    </td>
                                                )}

                                                {visibleColumns.depreciation && (
                                                    <td className="px-4 py-4 text-right font-black text-red-500 whitespace-nowrap">
                                                        - ₱{depData.accumulated.toLocaleString('en-US', {minimumFractionDigits: 2})}
                                                    </td>
                                                )}
                                                {visibleColumns.currentValue && (
                                                    <td className="px-4 py-4 text-right font-black text-emerald-700 whitespace-nowrap bg-emerald-50/50 pr-4">
                                                        ₱{depData.current.toLocaleString('en-US', {minimumFractionDigits: 2})}
                                                    </td>
                                                )}
                                                
                                                {canManageAssets && (
                                                    <td className="px-6 py-4 whitespace-nowrap text-right font-medium">
                                                        <div className="flex justify-end items-center gap-3">
                                                            <button onClick={() => openTransferModal(asset)} className="text-emerald-600 hover:text-emerald-900 font-bold text-xs">Trans</button>
                                                            <button onClick={() => openEditModal(asset)} className="text-indigo-600 hover:text-indigo-900 font-bold text-xs">Edit</button>
                                                            <button onClick={() => openAccountabilityModal(asset)} className="text-blue-600 hover:text-blue-900 font-bold text-xs">Acc</button>
                                                            {canArchiveAssets && <button onClick={() => handleArchive(asset?.id)} className="text-amber-600 hover:text-amber-900 font-bold text-xs">Archive</button>}
                                                        </div>
                                                    </td>
                                                )}
                                            </tr>
                                        )})
                                    )}
                                </tbody>
                            </table>
                        </div>

                        {/* 🟢 NEW: SCROLL FOOTER */}
                        <div className="bg-white px-5 py-3 border-t border-gray-200 flex flex-wrap gap-3 items-center justify-between">
                            <p className="text-sm text-gray-500 font-medium">Showing <span className="font-bold text-gray-900">{displayedAssets.length ? ((currentPage - 1) * pageSize) + 1 : 0}–{Math.min(currentPage * pageSize, displayedAssets.length)}</span> of <span className="font-bold text-gray-900">{displayedAssets.length}</span> filtered result(s).</p>
                            <div className="flex items-center gap-2">
                                <button type="button" disabled={currentPage === 1} onClick={() => changePage(currentPage - 1)} className="rounded border px-2 py-1 text-xs disabled:opacity-40">Previous</button>
                                <span className="flex items-center gap-1 text-xs font-bold text-gray-600">Page <PageNumberInput value={currentPage} max={totalPages} onChange={changePage} /> of {totalPages}</span>
                                <button type="button" disabled={currentPage === totalPages} onClick={() => changePage(currentPage + 1)} className="rounded border px-2 py-1 text-xs disabled:opacity-40">Next</button>
                            </div>
                        </div>
                    </div>
                    </>}
                    
                </div>
            </div>

            <Modal show={confirmDialog.isOpen} onClose={closeConfirm} maxWidth="sm">
                <div className="p-6">
                    <h2 className="text-lg font-black text-gray-900 uppercase tracking-wider">
                        {confirmDialog.title}
                    </h2>
                    <p className="mt-2 text-sm text-gray-500">
                        {confirmDialog.message}
                    </p>
                    <div className="mt-6 flex justify-end gap-3">
                        <SecondaryButton onClick={closeConfirm} className="font-black uppercase tracking-wider text-xs">
                            Cancel
                        </SecondaryButton>
                        {confirmDialog.actionType === 'danger' ? (
                            <button 
                                onClick={() => { confirmDialog.onConfirm(); closeConfirm(); }} 
                                className="inline-flex items-center px-4 py-2 bg-red-600 border border-transparent rounded-md font-black text-xs text-white uppercase tracking-wider hover:bg-red-500 focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2 transition ease-in-out duration-150"
                            >
                                Confirm
                            </button>
                        ) : (
                            <PrimaryButton 
                                onClick={() => { confirmDialog.onConfirm(); closeConfirm(); }} 
                                className={`${confirmDialog.actionType === 'warning' ? 'bg-amber-600 hover:bg-amber-700' : 'bg-emerald-600 hover:bg-emerald-700'} font-black uppercase tracking-wider text-xs`}
                            >
                                Confirm
                            </PrimaryButton>
                        )}
                    </div>
                </div>
            </Modal>

            {isModalOpen && (isEditMode || activeTab === 'addAsset') && (
            <AssetFormWrapper {...assetFormWrapperProps}>
                <form onSubmit={handleSubmit} className="p-8">
                    <h2 className="text-2xl font-black text-gray-900 mb-6 border-b pb-4">
                        {isEditMode ? 'Edit Asset Record' : 'Register New Asset'}
                    </h2>
                    
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-x-8 gap-y-6">
                        <div className="space-y-4">
                            <h3 className="text-xs font-black text-indigo-500 uppercase tracking-widest border-b border-indigo-100 pb-2">Basic Info</h3>
                            <div><InputLabel value="Asset Name *" /><TextInput className="w-full mt-1 text-sm font-bold" value={data.name || ''} onChange={e => setData('name', e.target.value)} required /></div>
                            <div>
                                <InputLabel value="Asset Tag" />
                                {isMulti ? (
                                    <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-mono font-bold py-2 bg-gray-50" value={unitIndex} onChange={e => setUnitIndex(Number(e.target.value))}>
                                        {previewTags.map((tag, i) => <option key={tag} value={i}>{tag}</option>)}
                                    </select>
                                ) : (
                                    <TextInput className="w-full mt-1 text-sm font-mono font-bold bg-gray-100 text-gray-500 cursor-not-allowed" value={data.asset_tag || ''} readOnly tabIndex={-1} placeholder={!isEditMode && !data.branch ? 'Choose a branch to generate a tag' : ''} />
                                )}
                                {errors.asset_tag && <InputError message={errors.asset_tag} className="mt-1" />}
                                <p className="mt-1 text-xs text-gray-500">
                                    {isEditMode
                                        ? 'Asset tags are assigned automatically and cannot be changed.'
                                        : isMulti
                                            ? `${previewTags[0] || ''} to ${previewTags[previewTags.length - 1] || ''}: ${qtyNumber} separate assets will be created. Pick a tag to edit that unit's own details.`
                                            : 'Assigned automatically from the branch. Change the branch to change the tag.'}
                                </p>
                            </div>
                            
                            <div>
                                <InputLabel value="Category" />
                                <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.category || ''} onChange={e => setData('category', e.target.value)}>
                                    <option value="">Select Category</option>
                                    {categoryOptionsFor(data.category).map(category => <option key={category} value={category}>{category}</option>)}
                                </select>
                            </div>
                            
                            <div><InputLabel value="Classification" /><TextInput className="w-full mt-1 text-sm font-bold" value={data.classification || ''} onChange={e => setData('classification', e.target.value)} placeholder="e.g. Laptop, Chair" /></div>
                            <div>
                                <InputLabel value="Condition *" />
                                <select required className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={unitValue('condition', 'Good') || 'Good'} onChange={e => setUnitValue('condition', e.target.value)}>
                                    {conditionOptionsFor(unitValue('condition', 'Good')).map(condition => <option key={condition} value={condition}>{condition}</option>)}
                                </select>
                            </div>
                        </div>

                        <div className="space-y-4">
                            <h3 className="text-xs font-black text-emerald-500 uppercase tracking-widest border-b border-emerald-100 pb-2">Identification</h3>
                            {isMulti && <div className="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-bold text-emerald-800">Editing {previewTags[unitIndex]} ({unitIndex + 1} of {qtyNumber}). Model, serial, color, remarks, condition and photo are saved per tag. Everything else is shared.</div>}
                            <div><InputLabel value="Model No." /><TextInput className="w-full mt-1 text-sm font-bold" value={unitValue('model_no')} onChange={e => setUnitValue('model_no', e.target.value)} /></div>
                            <div><InputLabel value="Serial No." /><TextInput className="w-full mt-1 text-sm font-mono font-bold" value={unitValue('serial_no')} onChange={e => setUnitValue('serial_no', e.target.value)} /></div>
                            <div><InputLabel value="Color" /><TextInput className="w-full mt-1 text-sm font-bold" value={unitValue('color')} onChange={e => setUnitValue('color', e.target.value)} /></div>
                            <div><InputLabel value="Remarks" /><textarea rows={3} maxLength={1000} className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm" value={unitValue('remarks')} onChange={e => setUnitValue('remarks', e.target.value)} placeholder="Optional notes about this asset" />{errors?.remarks && <p className="mt-1 text-xs font-bold text-red-600">{errors.remarks}</p>}</div>
                            <div>
                                <InputLabel value="Asset Status *" />
                                <select required className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.asset_status || 'New'} onChange={e => setData('asset_status', e.target.value)}>
                                    {statusOptionsFor(data.asset_status || 'New').map(status => <option key={status} value={status}>{status}</option>)}
                                </select>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div><InputLabel value="Quantity" /><TextInput type="number" min="1" max={isEditMode ? undefined : 50} className="w-full mt-1 text-sm text-center font-bold" value={data.qty || ''} onChange={e => setData('qty', isEditMode || e.target.value === '' ? e.target.value : Math.min(50, Math.max(1, parseInt(e.target.value, 10) || 1)))} /></div>
                                <div><InputLabel value="Unit Value (₱)" /><TextInput type="number" step="0.01" className="w-full mt-1 text-sm text-right font-bold text-emerald-600" value={data.unit_value || ''} onChange={e => setData('unit_value', e.target.value)} /></div>
                            </div>
                        </div>

                        <div className="space-y-4">
                            <h3 className="text-xs font-black text-amber-500 uppercase tracking-widest border-b border-amber-100 pb-2">Location & Records</h3>
                            {isEditMode && <div className="relative">
                                <InputLabel value="Assigned Personnel" />
                                <div className="relative mt-1">
                                    <input
                                        type="text"
                                        className="w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm py-2 pl-3 pr-10 cursor-pointer bg-white font-bold"
                                        placeholder="Search personnel..."
                                        value={isUserDropdownOpen ? userSearchTerm : (getSelectedUserName(data.user_id) || '')}
                                        onClick={() => { setIsUserDropdownOpen(true); setUserSearchTerm(''); }}
                                        onChange={(e) => { setUserSearchTerm(e.target.value); setIsUserDropdownOpen(true); }}
                                        onBlur={() => setTimeout(() => setIsUserDropdownOpen(false), 200)}
                                    />
                                    <div className="absolute inset-y-0 right-0 flex items-center pr-2 pointer-events-none">
                                        <svg className="h-5 w-5 text-gray-400" viewBox="0 0 20 20" fill="currentColor"><path fillRule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clipRule="evenodd" /></svg>
                                    </div>
                                </div>
                                {isUserDropdownOpen && (
                                    <div className="absolute z-50 w-full mt-1 bg-white border border-gray-200 rounded-md shadow-lg max-h-60 overflow-auto">
                                        <ul className="py-1 text-sm text-gray-700">
                                            <li className={`px-4 py-2 cursor-pointer hover:bg-indigo-50 hover:text-indigo-700 ${!data.user_id ? 'bg-indigo-50 font-bold text-indigo-700' : ''}`}
                                                onMouseDown={(e) => { e.preventDefault(); setData('user_id', ''); setIsUserDropdownOpen(false); }}>
                                                - None -
                                            </li>
                                            {safeUsers.filter(u => u && u.id && getSafeStr(u.name).includes(getSafeStr(userSearchTerm))).map((u) => (
                                                <li key={u.id} className={`px-4 py-2 cursor-pointer hover:bg-indigo-50 hover:text-indigo-700 ${String(data.user_id) === String(u.id) ? 'bg-indigo-50 font-bold text-indigo-700' : ''}`}
                                                    onMouseDown={(e) => { e.preventDefault(); setData('user_id', u.id); setIsUserDropdownOpen(false); }}>
                                                    {u.name}
                                                </li>
                                            ))}
                                        </ul>
                                    </div>
                                )}
                            </div>}

                            <div>
                                <InputLabel value={isEditMode ? 'Branch' : 'Branch *'} />
                                <select required={!isEditMode} className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.branch || ''} onChange={e => changeAssetBranch(e.target.value)}>
                                    <option value="">Select Branch</option>
                                    {safeBranches.map((branch, idx) => { const name = branchName(branch); return name ? <option key={idx} value={name}>{branchLabel(branch)}</option> : null; })}
                                </select>
                            </div>
                            
                            <div>
                                <InputLabel value="Department" />
                                <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.department || ''} onChange={e => setData('department', e.target.value)}>
                                    <option value="">Select Department</option>
                                    {assetDepartments.map((dept, idx) => <option key={idx} value={dept}>{dept}</option>)}
                                </select>
                            </div>
                            {!isEditMode && (
                                <AssetsAddAccountabilityFields
                                    users={safeUsers}
                                    leaderUserIds={leaderUserIds}
                                    branch={data.branch}
                                    department={data.department}
                                    accountabilityType={data.accountability_type}
                                    userId={data.user_id}
                                    userIds={data.user_ids}
                                    teamLeaderId={data.team_leader_id}
                                    errors={errors}
                                    onChange={changes => setData(current => ({ ...current, ...changes }))}
                                />
                            )}

                            <div>
                                <InputLabel value="Area" className="font-black text-xs" />
                                <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.area || ''} onChange={e => setData('area', e.target.value)} disabled={!data.branch}>
                                    <option value="">Select Area</option>
                                    {areaOptionsFor(data.branch, data.area).map(area => <option key={area} value={area}>{area}</option>)}
                                </select>
                            </div>

                            <div><InputLabel value="Supplier Name" /><TextInput className="w-full mt-1 text-sm font-bold" value={data.supplier_name || ''} onChange={e => setData('supplier_name', e.target.value)} placeholder="e.g. PC Express" /></div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="col-span-1"><InputLabel value="Purchased Date" /><TextInput type="date" className="w-full mt-1 text-xs font-bold" value={data.purchase_date || ''} onChange={e => setData('purchase_date', e.target.value)} /></div>
                                <div className="col-span-1">
                                    <InputLabel value="Warranty Exp." />
                                    <TextInput type="date" className="w-full mt-1 text-xs font-bold" value={data.warranty_expiration || ''} onChange={e => setData('warranty_expiration', e.target.value)} />
                                    {errors.warranty_expiration && <InputError message={errors.warranty_expiration} className="mt-2" />}
                                </div>
                            </div>
                            <div><InputLabel value="Depreciation (Months)" /><TextInput className="w-full mt-1 text-xs font-bold bg-gray-100 text-gray-500 cursor-not-allowed" value={calculateDepreciationMonths(data.purchase_date)} readOnly placeholder="Auto-calc" /></div>
                        </div>
                    </div>
                    
                    <div className="mt-6 pt-6 border-t border-gray-100">
                        <InputLabel value={isMulti ? 'Asset Image for ' + (previewTags[unitIndex] || 'this tag') + ' (Optional)' : 'Asset Image (Optional)'} className="mb-2" />
                        <div className="flex flex-col sm:flex-row gap-6 items-start">
                            <div className="w-full sm:w-1/3">
                                <AssetImageSourceButtons onSelect={file => {
                                        clearErrors('image', `units.${unitIndex}.image`);
                                        if (isMulti) {
                                            setUnitValue('image', file || null);
                                            setUnitPreviews(previews => ({ ...previews, [unitIndex]: file ? URL.createObjectURL(file) : null }));
                                            return;
                                        }
                                        setData('image', file);
                                        setImagePreview(file ? URL.createObjectURL(file) : null);
                                    }} />
                                <p className="mt-1 text-xs text-gray-500">Choose an existing image or take a picture. For multiple assets, each photo is saved with the selected tag.</p>
                                {errors.image && <InputError message={errors.image} className="mt-2" />}
                            </div>
                            <div className="w-full sm:w-2/3">
                                <div className="w-full h-48 bg-gray-50 rounded-lg border-2 border-dashed border-gray-300 overflow-hidden flex items-center justify-center">
                                    {(isMulti ? unitPreviews[unitIndex] : imagePreview) ? (
                                        <img src={isMulti ? unitPreviews[unitIndex] : imagePreview} alt="Preview" className="h-full w-full object-contain p-2" />
                                    ) : (
                                        <div className="text-center">
                                            <svg className="mx-auto h-8 w-8 text-gray-300" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
                                            <span className="mt-2 block text-xs font-medium text-gray-400">No Image Uploaded</span>
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div className="mt-8 flex justify-end gap-3 border-t border-gray-100 pt-6">
                        <SecondaryButton type="button" onClick={closeModal} className="font-black uppercase tracking-wider text-xs">Cancel</SecondaryButton>
                        <PrimaryButton type="submit" disabled={processing} className="font-black uppercase tracking-wider text-xs bg-indigo-600 hover:bg-indigo-700">
                            {isEditMode ? 'Update Asset Data' : 'Save New Asset'}
                        </PrimaryButton>
                    </div>
                </form>
            </AssetFormWrapper>
            )}

            <Modal show={isViewModalOpen} onClose={closeViewModal} maxWidth="3xl">
                {viewingAsset && (
                    <div className="p-8">
                        <div className="flex justify-between items-start mb-6 border-b pb-4">
                            <div className="flex gap-6 items-center">
                                <div>
                                    <h2 className="text-2xl font-black text-gray-900">{viewingAsset?.name}</h2>
                                    <p className="text-sm font-bold text-indigo-600 mt-1 uppercase tracking-wider">{viewingAsset?.asset_tag}</p>
                                </div>
                            </div>
                            <div className="flex flex-col items-end gap-2">
                                <span className={`px-4 py-1.5 inline-flex text-[10px] font-black uppercase tracking-widest rounded-full border ${
                                    viewingAsset?.condition === 'Good' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' :
                                    viewingAsset?.condition === 'Broken' ? 'bg-red-50 text-red-700 border-red-200' :
                                    viewingAsset?.condition === 'For Repair' ? 'bg-amber-50 text-amber-700 border-amber-200' :
                                    viewingAsset?.condition === 'Defective' ? 'bg-orange-50 text-orange-700 border-orange-200' :
                                    viewingAsset?.condition === 'For checking' ? 'bg-blue-50 text-blue-700 border-blue-200' :
                                    viewingAsset?.condition === 'Missing' ? 'bg-gray-100 text-gray-700 border-gray-300' :
                                    viewingAsset?.condition === 'Obsolete' ? 'bg-gray-200 text-gray-800 border-gray-400' :
                                    'bg-yellow-50 text-yellow-700 border-yellow-200'
                                }`}>
                                    {viewingAsset?.condition || 'Unknown'}
                                </span>
                                <span className="text-[10px] uppercase font-black text-gray-400 tracking-wider">
                                    Status: <span className="text-gray-700">{viewingAsset?.asset_status || 'Assigned'}</span>
                                </span>
                            </div>
                        </div>

                        {viewingAssetPhoto && !assetPhotoLoadFailed ? (
                            <button
                                type="button"
                                onClick={() => setIsAssetPhotoExpanded(true)}
                                aria-label={`View full photo for ${viewingAsset?.name || 'this asset'}`}
                                className="mb-6 flex w-full items-center gap-4 rounded-xl border border-gray-200 bg-gray-50 p-3 text-left transition hover:border-indigo-300 hover:bg-indigo-50/50 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                            >
                                <img
                                    src={viewingAssetPhoto}
                                    alt=""
                                    className="h-20 w-24 shrink-0 rounded-lg border border-gray-200 bg-white object-cover"
                                    onError={() => setAssetPhotoLoadFailed(true)}
                                />
                                <span className="min-w-0 flex-1">
                                    <span className="block text-sm font-bold text-gray-900">Asset photo</span>
                                    <span className="mt-1 block text-xs text-gray-500">Click to view full size</span>
                                </span>
                                <svg className="h-5 w-5 shrink-0 text-indigo-600" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.8" d="M8 3H5a2 2 0 0 0-2 2v3m13-5h3a2 2 0 0 1 2 2v3M3 16v3a2 2 0 0 0 2 2h3m13-5v3a2 2 0 0 1-2 2h-3M9 9h6v6H9z" />
                                </svg>
                            </button>
                        ) : (
                            <div role="status" className="mb-6 flex items-center gap-3 rounded-xl border border-dashed border-gray-200 bg-gray-50 px-4 py-3">
                                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-white text-gray-400 ring-1 ring-gray-200">
                                    <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.7" d="M4 5.75A1.75 1.75 0 0 1 5.75 4h12.5A1.75 1.75 0 0 1 20 5.75v12.5A1.75 1.75 0 0 1 18.25 20H5.75A1.75 1.75 0 0 1 4 18.25V5.75Z" />
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1.7" d="m5 16 4.5-4.5a1.5 1.5 0 0 1 2.12 0L16 16m-2.5-2.5 1.38-1.38a1.5 1.5 0 0 1 2.12 0L20 15" />
                                        <circle cx="9" cy="8.5" r="1.25" strokeWidth="1.7" />
                                    </svg>
                                </span>
                                <span className="min-w-0">
                                    <span className="block text-sm font-bold text-gray-700">
                                        {assetPhotoLoadFailed ? 'Photo unavailable' : 'No photo linked to this asset'}
                                    </span>
                                    <span className="mt-0.5 block text-xs text-gray-500">
                                        {assetPhotoLoadFailed ? 'The approved OneDrive photo could not be loaded.' : 'An approved OneDrive photo will appear here.'}
                                    </span>
                                </span>
                            </div>
                        )}

                        <div className="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-6 text-sm">
                            <div className="space-y-4 bg-gray-50 p-5 rounded-lg border border-gray-100">
                                <h4 className="text-[11px] font-black text-gray-400 uppercase tracking-wider mb-2">Specifications</h4>
                                <div className="flex justify-between border-b border-gray-200 pb-2"><span className="text-gray-500 font-bold text-xs">Category:</span> <span className="font-black text-gray-900 text-xs">{viewingAsset?.category || 'N/A'}</span></div>
                                <div className="flex justify-between border-b border-gray-200 pb-2"><span className="text-gray-500 font-bold text-xs">Classification:</span> <span className="font-black text-gray-900 text-xs">{viewingAsset?.classification || 'N/A'}</span></div>
                                <div className="flex justify-between border-b border-gray-200 pb-2"><span className="text-gray-500 font-bold text-xs">Model No:</span> <span className="font-black text-gray-900 text-xs">{viewingAsset?.model_no || 'N/A'}</span></div>
                                <div className="flex justify-between border-b border-gray-200 pb-2"><span className="text-gray-500 font-bold text-xs">Serial No:</span> <span className="font-black font-mono text-gray-900 text-xs">{viewingAsset?.serial_no || 'N/A'}</span></div>
                                <div className="flex justify-between border-b border-gray-200 pb-2"><span className="text-gray-500 font-bold text-xs">Color:</span> <span className="font-black text-gray-900 text-xs">{viewingAsset?.color || 'N/A'}</span></div>
                                <div className="pb-1"><span className="text-gray-500 font-bold text-xs">Remarks:</span> <p className="mt-1 whitespace-pre-line break-words font-black text-gray-900 text-xs">{viewingAsset?.remarks || 'None'}</p></div>
                            </div>

                            <div className="asset-detail-assignment-panel space-y-4 bg-indigo-50/50 p-5 rounded-lg border border-indigo-50">
                                <h4 className="text-[11px] font-black text-indigo-400 uppercase tracking-wider mb-2">Assignment Details</h4>
                                <div className="flex justify-between border-b border-indigo-100 pb-2">
                                    <span className="text-gray-500 font-bold text-xs">Assigned To:</span> 
                                    <span className="font-black text-indigo-700 text-xs text-right">
                                        {viewingAsset?.accountableUsers?.length ? (
                                            <span className="flex flex-col items-end gap-1">
                                                {viewingAsset.accountableUsers.map((user, index) => <span key={user.id}>{user.name}{user.pivot?.is_team_leader ? <span className="ml-1 text-[10px] text-indigo-500">(Team Leader)</span> : null}</span>)}
                                            </span>
                                        ) : (viewingAsset?.user ? viewingAsset?.user?.name : (viewingAsset?.assigned_personnel || '-'))}
                                    </span>
                                </div>
                                <div className="flex justify-between border-b border-indigo-100 pb-2"><span className="text-gray-500 font-bold text-xs">Accountability:</span><span className="font-black text-gray-900 text-xs capitalize">{viewingAsset?.accountability_type || 'personal'}</span></div>
                                <div className="flex justify-between border-b border-indigo-100 pb-2"><span className="text-gray-500 font-bold text-xs">Branch:</span> <span className="font-black text-gray-900 text-xs">{getBranchValue(viewingAsset?.branch) || 'N/A'}</span></div>
                                <div className="flex justify-between border-b border-indigo-100 pb-2"><span className="text-gray-500 font-bold text-xs">Department:</span> <span className="font-black text-gray-900 text-xs">{viewingAsset?.department || 'N/A'}</span></div>
                                <div className="flex justify-between pb-1"><span className="text-gray-500 font-bold text-xs">Area:</span> <span className="font-black text-gray-900 text-xs">{viewingAsset?.area || 'N/A'}</span></div>
                            </div>

                            <div className="asset-detail-financial-panel space-y-4 bg-emerald-50/50 p-5 rounded-lg border border-emerald-50 md:col-span-2">
                                <h4 className="text-[11px] font-black text-emerald-500 uppercase tracking-wider mb-2">Procurement & Financials</h4>
                                <div className="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-4">
                                    <div className="flex justify-between border-b border-emerald-100 pb-2"><span className="text-gray-500 font-bold text-xs">Supplier:</span> <span className="font-black text-gray-900 text-xs">{viewingAsset?.supplier_name || 'N/A'}</span></div>
                                    <div className="flex justify-between border-b border-emerald-100 pb-2"><span className="text-gray-500 font-bold text-xs">Purchase Date:</span> <span className="font-black text-gray-900 text-xs">{safeFormatDate(viewingAsset?.purchase_date)}</span></div>
                                    <div className="flex justify-between border-b border-emerald-100 pb-2">
                                        <span className="text-gray-500 font-bold text-xs">Warranty Exp:</span> 
                                        <span className={`font-black text-xs ${isWarrantyExpired(viewingAsset?.warranty_expiration) ? 'text-red-600' : 'text-gray-900'}`}>
                                            {safeFormatDate(viewingAsset?.warranty_expiration)}
                                        </span>
                                    </div>
                                    <div className="flex justify-between border-b border-emerald-100 pb-2">
                                        <span className="text-gray-500 font-bold text-xs">Depreciation Time:</span> 
                                        <span className="font-black text-gray-900 text-xs">{calculateDepreciationMonths(viewingAsset?.purchase_date)}</span>
                                    </div>
                                    
                                    <div className="flex justify-between border-b border-emerald-100 pb-2 mt-2">
                                        <span className="text-gray-500 font-bold text-xs">Original Value (Qty {viewingAsset?.qty || 1}):</span> 
                                        <span className="font-black text-gray-900 text-xs">₱{parseFloat(viewingAsset?.total_value || (viewingAsset?.unit_value * viewingAsset?.qty) || 0).toLocaleString('en-US', {minimumFractionDigits: 2})}</span>
                                    </div>
                                    <div className="flex justify-between border-b border-emerald-100 pb-2">
                                        <span className="text-gray-500 font-bold text-xs">Accumulated Depreciation:</span> 
                                        <span className="font-black text-red-500 text-xs">- ₱{getDepreciationData(viewingAsset).accumulated.toLocaleString('en-US', {minimumFractionDigits: 2})}</span>
                                    </div>
                                    <div className="asset-detail-current-value flex justify-between pb-1 pt-2 bg-emerald-100/50 px-2 rounded -mx-2">
                                        <span className="text-emerald-800 font-black text-xs uppercase">Current Book Value:</span> 
                                        <span className="font-black text-emerald-700 text-sm">₱{getDepreciationData(viewingAsset).current.toLocaleString('en-US', {minimumFractionDigits: 2})}</span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <AssetAccountabilityHistory assetId={viewingAsset?.id} canMarkPaper={canRecordPaperAcknowledgment} />

                        <div className="mt-8 flex justify-end gap-3">
                            {viewingAsset?.image_path && (
                                <a
                                    href={route('admin.assets.sticker', viewingAsset.id)}
                                    className="inline-flex items-center rounded-md border border-indigo-600 bg-indigo-600 px-4 py-2 text-xs font-black uppercase tracking-widest text-white shadow-sm transition hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                                >
                                    Download Sticker PDF
                                </a>
                            )}
                            <PrimaryButton type="button" onClick={closeViewModal} className="font-black tracking-widest uppercase text-xs">Close</PrimaryButton>
                        </div>
                    </div>
                )}
            </Modal>

            <Modal
                show={isAssetPhotoExpanded && Boolean(viewingAssetPhoto) && !assetPhotoLoadFailed}
                onClose={() => setIsAssetPhotoExpanded(false)}
                maxWidth="7xl"
            >
                <div className="overflow-hidden rounded-2xl bg-gray-950">
                    <div className="flex items-center justify-between gap-4 px-5 py-4 text-white">
                        <div className="min-w-0">
                            <p className="truncate text-sm font-bold">{viewingAsset?.name}</p>
                            <p className="mt-0.5 text-xs text-gray-400">{viewingAsset?.asset_tag}</p>
                        </div>
                        <button
                            type="button"
                            onClick={() => setIsAssetPhotoExpanded(false)}
                            aria-label="Close full-size asset photo"
                            className="rounded-full p-2 text-gray-300 transition hover:bg-white/10 hover:text-white focus:outline-none focus:ring-2 focus:ring-white"
                        >
                            <svg className="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="m6 6 12 12M18 6 6 18" />
                            </svg>
                        </button>
                    </div>
                    <div className="flex min-h-[50vh] max-h-[78vh] items-center justify-center bg-black px-3 py-4 sm:px-6">
                        <img
                            src={viewingAssetPhoto}
                            alt={`${viewingAsset?.name || 'Asset'} (${viewingAsset?.asset_tag || ''})`}
                            className="max-h-[72vh] max-w-full rounded-lg object-contain"
                            onError={() => setAssetPhotoLoadFailed(true)}
                        />
                    </div>
                </div>
            </Modal>

            <Modal show={isBulkTransferModalOpen} onClose={closeBulkTransferModal} maxWidth="md">
                <form onSubmit={handleBulkTransferSubmit} className="p-6">
                    <h2 className="text-xl font-black text-gray-900 mb-6 uppercase tracking-wider">Bulk Transfer Assets</h2>
                    <div className="space-y-4">
                        <div className="flex gap-5 text-sm font-bold">
                            <label className="flex items-center gap-2"><input type="radio" checked={bulkTransferForm.data.accountability_type === 'personal'} onChange={() => bulkTransferForm.setData({ accountability_type: 'personal', user_ids: [], team_leader_id: '' })} /> Personal</label>
                            <label className="flex items-center gap-2"><input type="radio" checked={bulkTransferForm.data.accountability_type === 'shared'} onChange={() => bulkTransferForm.setData('accountability_type', 'shared')} /> Shared</label>
                        </div>
                        {bulkTransferForm.data.accountability_type === 'shared' && <div className="border rounded-md p-3 max-h-48 overflow-y-auto">
                            <p className="text-xs text-gray-500 mb-2">Select all employees who will share these assets.</p>
                            {safeUsers.map(user => <label key={user.id} className="flex items-center gap-2 py-1 text-sm"><input type="checkbox" checked={(bulkTransferForm.data.user_ids || []).map(Number).includes(Number(user.id))} onChange={() => { const ids = (bulkTransferForm.data.user_ids || []).map(Number); bulkTransferForm.setData('user_ids', ids.includes(Number(user.id)) ? ids.filter(id => id !== Number(user.id)) : [...ids, Number(user.id)]); }} />{user.name}</label>)}
                            <select className="w-full mt-2 border-gray-300 rounded-md text-sm" value={bulkTransferForm.data.team_leader_id || ''} onChange={e => bulkTransferForm.setData('team_leader_id', e.target.value)}><option value="">Select team leader</option>{safeUsers.filter(user => (bulkTransferForm.data.user_ids || []).map(Number).includes(Number(user.id))).map(user => <option key={user.id} value={user.id}>{user.name}</option>)}</select>
                        </div>}
                        <div className="relative">
                            <InputLabel value="New Assigned Personnel" className="font-black text-xs" />
                            <div className="relative mt-1">
                                <input
                                    type="text"
                                    className="w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm font-bold py-2 pl-3 pr-10 cursor-pointer bg-white"
                                    placeholder="Search personnel..."
                                    value={isUserDropdownOpen ? userSearchTerm : (getSelectedUserName(bulkTransferForm.data.user_id) || '')}
                                    onClick={() => { setIsUserDropdownOpen(true); setUserSearchTerm(''); }}
                                    onChange={(e) => { setUserSearchTerm(e.target.value); setIsUserDropdownOpen(true); }}
                                    onBlur={() => setTimeout(() => setIsUserDropdownOpen(false), 200)}
                                />
                                <div className="absolute inset-y-0 right-0 flex items-center pr-2 pointer-events-none">
                                    <svg className="h-5 w-5 text-gray-400" viewBox="0 0 20 20" fill="currentColor"><path fillRule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clipRule="evenodd" /></svg>
                                </div>
                            </div>
                            {isUserDropdownOpen && (
                                <div className="absolute z-50 w-full mt-1 bg-white border border-gray-200 rounded-md shadow-lg max-h-60 overflow-auto">
                                    <ul className="py-1 text-sm font-bold text-gray-700">
                                        <li className={`px-4 py-2 cursor-pointer hover:bg-indigo-50 hover:text-indigo-700 ${!bulkTransferForm.data.user_id ? 'bg-indigo-50 font-black text-indigo-700' : ''}`}
                                            onMouseDown={(e) => { e.preventDefault(); bulkTransferForm.setData('user_id', ''); setIsUserDropdownOpen(false); }}>
                                            - None -
                                        </li>
                                        {safeUsers.filter(u => u && u.id && getSafeStr(u.name).includes(getSafeStr(userSearchTerm))).map((u) => (
                                            <li key={u.id} className={`px-4 py-2 cursor-pointer hover:bg-indigo-50 hover:text-indigo-700 ${String(bulkTransferForm.data.user_id) === String(u.id) ? 'bg-indigo-50 font-black text-indigo-700' : ''}`}
                                                onMouseDown={(e) => { e.preventDefault(); bulkTransferForm.setData('user_id', u.id); setIsUserDropdownOpen(false); }}>
                                                {u.name}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>

                        <div>
                            <InputLabel value="New Branch" className="font-black text-xs" />
                            <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={bulkTransferForm.data.branch || ''} onChange={e => bulkTransferForm.setData('branch', e.target.value)}>
                                <option value="">Select Branch</option>
                                {safeBranches.map((branch, idx) => { const name = branchName(branch); return name ? <option key={idx} value={name}>{branchLabel(branch)}</option> : null; })}
                            </select>
                        </div>
                        
                        <div>
                            <InputLabel value="New Department" className="font-black text-xs" />
                            <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={bulkTransferForm.data.department || ''} onChange={e => bulkTransferForm.setData('department', e.target.value)}>
                                <option value="">Select Department</option>
                                {allDepartments.map((dept, idx) => <option key={idx} value={dept}>{dept}</option>)}
                            </select>
                        </div>
                    </div>
                    <div className="mt-8 flex justify-end gap-3 border-t pt-4">
                        <SecondaryButton type="button" onClick={closeBulkTransferModal} className="font-black uppercase tracking-wider text-xs">Cancel</SecondaryButton>
                        <PrimaryButton type="submit" disabled={bulkTransferForm.processing} className="font-black uppercase tracking-wider text-xs">Apply Action</PrimaryButton>
                    </div>
                </form>
            </Modal>

            <Modal show={isTransferModalOpen} onClose={closeTransferModal} maxWidth="md">
                <form onSubmit={handleTransferSubmit} className="p-6">
                    <h2 className="text-xl font-black text-gray-900 mb-6 uppercase tracking-wider">Transfer Asset</h2>
                    <div className="space-y-4">
                        <div className="flex flex-wrap gap-5 text-sm font-bold">
                            <label className="flex items-center gap-2"><input type="radio" checked={data.accountability_type === 'personal'} onChange={() => { setData({ accountability_type: 'personal', user_ids: [], team_leader_id: '', user_id: '' }); setIsSharedEmployeeDropdownOpen(false); }} /> Personal Accountability</label>
                            <label className="flex items-center gap-2"><input type="radio" checked={data.accountability_type === 'shared'} onChange={() => setData('accountability_type', 'shared')} /> Shared Accountability</label>
                        </div>
                        {data.accountability_type === 'shared' && <div className="rounded-md border border-indigo-100 bg-indigo-50/50 p-3">
                            <div className="flex items-center justify-between"><p className="text-xs font-bold text-gray-600">Shared employees</p><button type="button" className="text-xs font-bold text-red-700 underline" onClick={() => setData('user_ids', data.team_leader_id ? [Number(data.team_leader_id)] : [])}>Clear selected</button></div>
                            <div className="mt-2 rounded-md border border-indigo-200 bg-white p-2"><p className="mb-1 text-[11px] font-black uppercase tracking-wide text-gray-500">Selected employees ({selectedTransferUsers.length})</p>{selectedTransferUsers.length ? <div className="flex max-h-24 flex-wrap gap-1 overflow-y-auto">{selectedTransferUsers.map(user => { const isTeamLeader = Number(user.id) === Number(data.team_leader_id); return <span key={user.id} className="inline-flex items-center gap-1 rounded-full bg-indigo-100 px-2 py-1 text-xs font-bold text-indigo-800">{user.name}{isTeamLeader ? ' • team leader' : <button type="button" onClick={() => setData({ ...data, user_ids: data.user_ids.filter(id => Number(id) !== Number(user.id)), team_leader_id: Number(data.team_leader_id) === Number(user.id) ? '' : data.team_leader_id })} className="font-black text-red-600" aria-label={`Remove ${user.name}`}>×</button>}</span>; })}</div> : <p className="text-xs text-gray-500">No employees selected.</p>}</div>
                            <div
                                className="relative mt-2"
                                onBlur={event => {
                                    if (!event.currentTarget.contains(event.relatedTarget)) setIsSharedEmployeeDropdownOpen(false);
                                }}
                            >
                                <input
                                    ref={sharedEmployeeSearchInputRef}
                                    type="text"
                                    value={sharedEmployeeSearch}
                                    onFocus={() => setIsSharedEmployeeDropdownOpen(true)}
                                    onChange={event => {
                                        setSharedEmployeeSearch(event.target.value);
                                        setIsSharedEmployeeDropdownOpen(true);
                                    }}
                                    onKeyDown={event => {
                                        if (event.key === 'Escape') setIsSharedEmployeeDropdownOpen(false);
                                        if (event.key === 'ArrowDown' && isSharedEmployeeDropdownOpen && sharedEmployeeChoices.length) {
                                            event.preventDefault();
                                            document.getElementById('shared-employee-options')?.querySelector('button')?.focus();
                                        }
                                        if (event.key === 'Enter') {
                                            event.preventDefault();
                                            if (isSharedEmployeeDropdownOpen && sharedEmployeeChoices.length) selectSharedEmployee(sharedEmployeeChoices[0]);
                                        }
                                    }}
                                    aria-label="Search employees to add"
                                    aria-expanded={isSharedEmployeeDropdownOpen}
                                    aria-controls={isSharedEmployeeDropdownOpen ? 'shared-employee-options' : undefined}
                                    aria-autocomplete="list"
                                    autoComplete="off"
                                    className="w-full rounded-md border-gray-300 bg-white py-2 pl-3 pr-10 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    placeholder="Choose an employee or type to search..."
                                />
                                <div className="pointer-events-none absolute inset-y-0 right-0 flex items-center pr-3">
                                    <svg className="h-5 w-5 text-gray-400" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                                        <path fillRule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clipRule="evenodd" />
                                    </svg>
                                </div>
                                {isSharedEmployeeDropdownOpen && (
                                    <div id="shared-employee-options" role="listbox" aria-label="Matching employees" className="absolute z-50 mt-1 max-h-52 w-full overflow-y-auto rounded-md border border-gray-200 bg-white py-1 shadow-lg">
                                        {sharedEmployeeChoices.length ? sharedEmployeeChoices.map(user => (
                                            <button
                                                key={user.id}
                                                type="button"
                                                role="option"
                                                aria-selected="false"
                                                onMouseDown={event => event.preventDefault()}
                                                onClick={() => selectSharedEmployee(user)}
                                                className="block w-full px-3 py-2 text-left text-sm text-gray-700 hover:bg-indigo-50 hover:text-indigo-700 focus:bg-indigo-50 focus:text-indigo-700 focus:outline-none"
                                            >
                                                {user.name} — {user.position?.name || user.position || 'No position'} ({user.department?.name || user.department || 'No department'})
                                            </button>
                                        )) : (
                                            <p className="px-3 py-2 text-sm text-gray-500">No matching employees.</p>
                                        )}
                                    </div>
                                )}
                            </div>
                            <select className="mt-2 w-full rounded-md border-gray-300 text-sm" value={data.team_leader_id || ''} onChange={e => setData('team_leader_id', e.target.value)}><option value="">Select team leader</option>{transferLeaderCandidates.map(user => <option key={user.id} value={user.id}>{user.name}</option>)}</select>
                        </div>}
                        {data.accountability_type === 'personal' && <>
                        <div className="relative">
                            <InputLabel value="New Assigned Personnel" className="font-black text-xs" />
                            <div className="relative mt-1">
                                <input
                                    type="text"
                                    className="w-full border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm text-sm font-bold py-2 pl-3 pr-10 cursor-pointer bg-white"
                                    placeholder="Search personnel..."
                                    value={isUserDropdownOpen ? userSearchTerm : (getSelectedUserName(data.user_id) || '')}
                                    onClick={() => { setIsUserDropdownOpen(true); setUserSearchTerm(''); }}
                                    onChange={(e) => { setUserSearchTerm(e.target.value); setIsUserDropdownOpen(true); }}
                                    onBlur={() => setTimeout(() => setIsUserDropdownOpen(false), 200)}
                                />
                                <div className="absolute inset-y-0 right-0 flex items-center pr-2 pointer-events-none">
                                    <svg className="h-5 w-5 text-gray-400" viewBox="0 0 20 20" fill="currentColor"><path fillRule="evenodd" d="M5.293 7.293a1 1 0 011.414 0L10 10.586l3.293-3.293a1 1 0 111.414 1.414l-4 4a1 1 0 01-1.414 0l-4-4a1 1 0 010-1.414z" clipRule="evenodd" /></svg>
                                </div>
                            </div>
                            {isUserDropdownOpen && (
                                <div className="absolute z-50 w-full mt-1 bg-white border border-gray-200 rounded-md shadow-lg max-h-60 overflow-auto">
                                    <ul className="py-1 text-sm font-bold text-gray-700">
                                        <li className={`px-4 py-2 cursor-pointer hover:bg-indigo-50 hover:text-indigo-700 ${!data.user_id ? 'bg-indigo-50 font-black text-indigo-700' : ''}`}
                                            onMouseDown={(e) => { e.preventDefault(); setData('user_id', ''); setIsUserDropdownOpen(false); }}>
                                            - None -
                                        </li>
                                        {safeUsers.filter(u => u && u.id && getSafeStr(u.name).includes(getSafeStr(userSearchTerm))).map((u) => (
                                            <li key={u.id} className={`px-4 py-2 cursor-pointer hover:bg-indigo-50 hover:text-indigo-700 ${String(data.user_id) === String(u.id) ? 'bg-indigo-50 font-black text-indigo-700' : ''}`}
                                                onMouseDown={(e) => { e.preventDefault(); setData('user_id', u.id); setIsUserDropdownOpen(false); }}>
                                                {u.name}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>
                        </>}

                        <div>
                            <InputLabel value="New Branch" className="font-black text-xs" />
                            <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.branch || ''} onChange={e => changeAssetBranch(e.target.value)}>
                                <option value="">Select Branch</option>
                                {safeBranches.map((branch, idx) => { const name = branchName(branch); return name ? <option key={idx} value={name}>{branchLabel(branch)}</option> : null; })}
                            </select>
                        </div>
                        
                        <div>
                            <InputLabel value="New Department" className="font-black text-xs" />
                            <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.department || ''} onChange={e => setData('department', e.target.value)}>
                                <option value="">Select Department</option>
                                {allDepartments.map((dept, idx) => <option key={idx} value={dept}>{dept}</option>)}
                            </select>
                        </div>
                        
                        <div>
                            <InputLabel value="Area" className="font-black text-xs" />
                            <select className="w-full mt-1 border-gray-300 rounded-md shadow-sm text-sm font-bold py-2" value={data.area || ''} onChange={e => setData('area', e.target.value)} disabled={!data.branch}>
                                <option value="">Select Area</option>
                                {areaOptionsFor(data.branch, data.area).map(area => <option key={area} value={area}>{area}</option>)}
                            </select>
                        </div>

                    </div>

                    <div className="mt-8 flex justify-end gap-3 border-t pt-4">
                        <SecondaryButton type="button" onClick={unassignTransferAsset} className="mr-auto font-black uppercase tracking-wider text-xs !text-amber-700">Unassign</SecondaryButton><SecondaryButton type="button" onClick={closeTransferModal} className="font-black uppercase tracking-wider text-xs">Cancel</SecondaryButton>
                        <PrimaryButton type="submit" disabled={processing} className="font-black uppercase tracking-wider text-xs">Confirm</PrimaryButton>
                    </div>
                </form>
            </Modal>

            <Modal show={isImportModalOpen} onClose={closeImportModal} maxWidth="md">
                <form onSubmit={handleImportSubmit} className="p-6">
                    <h2 className="text-xl font-black text-gray-900 mb-2 uppercase tracking-wider">Upload Asset File</h2>
                    <p className="text-sm font-bold text-gray-500 mb-4">Upload the original Excel workbook or a CSV copy. The original file is retained for audit and reversal.</p>
                    
                    {importError && (
                        <div className="mb-4 bg-red-50 text-red-700 p-3 rounded-md text-sm border border-red-200">
                            <strong>Upload Failed:</strong> {importError}
                        </div>
                    )}

                    <div className="space-y-4">
                        <div>
                            <InputLabel value="Select Excel or CSV File" className="font-black text-xs" />
                            <input 
                                type="file" 
                                className="w-full mt-2 block text-sm text-gray-500 file:mr-4 file:py-2 file:px-4 file:rounded-md file:border-0 file:text-sm file:font-bold file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100 cursor-pointer border border-gray-300 rounded-md" 
                                accept=".csv,.xlsx,.xls"
                                onChange={e => setImportFile(e.target.files[0])} 
                                required 
                            />
                        </div>
                        <div>
                            <InputLabel value="Fallback Branch (optional)" className="font-black text-xs" />
                            <select value={importFallbackBranch} onChange={e => setImportFallbackBranch(e.target.value)} className="mt-2 block w-full rounded-md border-gray-300 text-sm font-bold">
                                <option value="">Use workbook Branch value</option>
                                {branchOptions.filter(branch => branch !== 'Unassigned').map(branch => {
                                    const location = safeBranches.find(item => branchName(item) === branch);
                                    return <option key={branch} value={branch}>{branchLabel(location) || branch}</option>;
                                })}
                            </select>
                            <p className="mt-1 text-xs text-gray-500">Branch prefix wins first: GH, MKT, ALB, MPF, or MBO. If no prefix exists, the workbook value is used, then this fallback.</p>
                        </div>
                    </div>
                    
                    <div className="mt-8 flex justify-end gap-3 border-t pt-4">
                        <SecondaryButton type="button" onClick={closeImportModal} className="font-black uppercase tracking-wider text-xs">Cancel</SecondaryButton>
                        <PrimaryButton type="submit" disabled={isUploading} className="bg-emerald-600 hover:bg-emerald-700 font-black uppercase tracking-wider text-xs">
                            {isUploading ? 'Uploading...' : 'Upload File'}
                        </PrimaryButton>
                    </div>
                </form>
            </Modal>

            <Modal show={isSavedImportsOpen} onClose={() => setIsSavedImportsOpen(false)} maxWidth="4xl">
                <div className="p-6">
                    <div className="flex items-center justify-between border-b pb-4">
                        <div>
                            <h2 className="text-xl font-black text-gray-900 uppercase tracking-wider">Saved Imports</h2>
                            <p className="mt-1 text-sm text-gray-500">Download original workbooks or remove the asset changes made by an import. The workbook is kept.</p>
                        </div>
                        <SecondaryButton type="button" onClick={() => loadSavedImports(savedImportsPage)} disabled={savedImportsLoading}>Refresh</SecondaryButton>
                    </div>
                    {savedImportsLoading ? (
                        <div className="py-12 text-center text-sm font-bold text-gray-500">Loading import history...</div>
                    ) : savedImports.length === 0 ? (
                        <div className="py-12 text-center text-sm text-gray-500">No saved imports yet.</div>
                    ) : (
                        <div className="mt-5 overflow-x-auto">
                            <table className="min-w-full text-left text-sm">
                                <thead className="bg-gray-50 text-[10px] uppercase tracking-wider text-gray-500">
                                    <tr><th className="px-3 py-3">Workbook</th><th className="px-3 py-3">Uploaded By</th><th className="px-3 py-3">Results</th><th className="px-3 py-3">Status</th><th className="px-3 py-3">Actions</th></tr>
                                </thead>
                                <tbody className="divide-y divide-gray-100">
                                    {savedImports.map(batch => (
                                        <tr key={batch.id}>
                                            <td className="px-3 py-3"><div className="font-bold text-gray-900">{batch.original_filename}</div><div className="text-xs text-gray-500">{safeFormatDate(batch.created_at)}</div></td>
                                            <td className="px-3 py-3 text-gray-700">{batch.uploader?.name || 'System'}</td>
                                            <td className="px-3 py-3 text-xs text-gray-700">{batch.created_count || 0} created · {batch.updated_count || 0} updated</td>
                                            <td className="px-3 py-3"><span className={`rounded-full px-2 py-1 text-[10px] font-black uppercase ${batch.status === 'reversed' ? 'bg-gray-100 text-gray-600' : batch.status === 'failed' ? 'bg-red-100 text-red-700' : 'bg-emerald-100 text-emerald-700'}`}>{batch.status}</span></td>
                                            <td className="px-3 py-3"><div className="flex flex-wrap gap-2"><a href={route('admin.assets.import-batches.download', batch.id)} className="text-xs font-black text-indigo-700 hover:underline">Download</a>{batch.status === 'completed' && <button type="button" onClick={() => requestImportDelete(batch)} className="text-xs font-black text-red-700 hover:underline">Delete</button>}</div></td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            <div className="mt-4 flex flex-wrap items-center justify-between gap-3 border-t pt-4">
                                <p className="text-xs text-gray-500">
                                    Showing {(savedImportsPage - 1) * 10 + 1}–{Math.min(savedImportsPage * 10, savedImportsTotal)} of {savedImportsTotal} workbook(s)
                                </p>
                                {savedImportsLastPage > 1 && (
                                    <div className="flex items-center gap-2">
                                        <SecondaryButton type="button" onClick={() => loadSavedImports(savedImportsPage - 1)} disabled={savedImportsLoading || savedImportsPage <= 1}>Previous</SecondaryButton>
                                        <span className="text-xs font-bold text-gray-600">Page {savedImportsPage} of {savedImportsLastPage}</span>
                                        <SecondaryButton type="button" onClick={() => loadSavedImports(savedImportsPage + 1)} disabled={savedImportsLoading || savedImportsPage >= savedImportsLastPage}>Next</SecondaryButton>
                                    </div>
                                )}
                            </div>
                        </div>
                    )}
                    <div className="mt-6 flex justify-end border-t pt-4"><PrimaryButton type="button" onClick={() => setIsSavedImportsOpen(false)}>Close</PrimaryButton></div>
                </div>
            </Modal>

            <Modal show={importDeleteConfirmation.stage === 1} onClose={closeImportDeleteConfirmation} maxWidth="sm">
                <div className="p-6">
                    <h2 className="text-lg font-black text-gray-900 uppercase tracking-wider">Delete Imported Asset Changes?</h2>
                    <p className="mt-2 text-sm text-gray-600">
                        This will remove assets created by <span className="font-bold">{importDeleteConfirmation.batch?.original_filename}</span> and restore assets it updated. The workbook will be archived to OneDrive and remain available for download in Saved Imports. Continue to the final confirmation?
                    </p>
                    <div className="mt-6 flex justify-end gap-3">
                        <SecondaryButton type="button" onClick={closeImportDeleteConfirmation}>Cancel</SecondaryButton>
                        <button type="button" onClick={() => setImportDeleteConfirmation(previous => ({ ...previous, stage: 2 }))} className="inline-flex items-center rounded-md border border-transparent bg-red-600 px-4 py-2 text-xs font-black uppercase tracking-wider text-white hover:bg-red-500">
                            Continue
                        </button>
                    </div>
                </div>
            </Modal>

            <Modal show={importDeleteConfirmation.stage === 2} onClose={closeImportDeleteConfirmation} maxWidth="sm">
                <div className="p-6">
                    <h2 className="text-lg font-black text-gray-900 uppercase tracking-wider">Confirm Delete</h2>
                    <p className="mt-2 text-sm text-gray-600">
                        Confirm again: undo the asset changes from <span className="font-bold">{importDeleteConfirmation.batch?.original_filename}</span>. Newly created assets will be removed, updated assets restored, and the workbook archived to OneDrive while remaining available for download in Saved Imports. This cannot be undone.
                    </p>
                    <div className="mt-6 flex justify-end gap-3">
                        <SecondaryButton type="button" onClick={closeImportDeleteConfirmation} disabled={isReversingImport}>Cancel</SecondaryButton>
                        <SecondaryButton type="button" onClick={() => setImportDeleteConfirmation(previous => ({ ...previous, stage: 1 }))} disabled={isReversingImport}>Back</SecondaryButton>
                        <button type="button" onClick={confirmImportDelete} disabled={isReversingImport} className="inline-flex items-center rounded-md border border-transparent bg-red-600 px-4 py-2 text-xs font-black uppercase tracking-wider text-white hover:bg-red-500 disabled:cursor-wait disabled:opacity-50">
                            {isReversingImport ? 'Deleting…' : 'Confirm Delete'}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* CUSTOM SYSTEM ALERT MODAL */}
            <Modal show={alertDialog.isOpen} onClose={closeAlert} maxWidth="sm">
                <div className="p-6 text-center">
                    <div className={`mx-auto flex items-center justify-center h-12 w-12 rounded-full mb-4 ${alertDialog.type === 'success' ? 'bg-emerald-100 text-emerald-600' : 'bg-red-100 text-red-600'}`}>
                        {alertDialog.type === 'success' ? (
                            <svg className="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M5 13l4 4L19 7" /></svg>
                        ) : (
                            <svg className="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" /></svg>
                        )}
                    </div>
                    <h2 className="text-lg font-black text-gray-900 uppercase tracking-wider mb-2">
                        {alertDialog.title}
                    </h2>
                    <p className="text-sm text-gray-500 mb-6">
                        {alertDialog.message}
                    </p>
                    <div className="flex justify-center">
                        <PrimaryButton onClick={closeAlert} className={`font-black uppercase tracking-wider text-xs ${alertDialog.type === 'success' ? '!bg-emerald-600 hover:!bg-emerald-700' : '!bg-red-600 hover:!bg-red-700'}`}>
                            Okay
                        </PrimaryButton>
                    </div>
                </div>
            </Modal>

            <AssetsExportOverviewModal
                show={isExportOverviewOpen}
                onClose={() => setIsExportOverviewOpen(false)}
                assets={exportAssets}
                onDownload={handleDownloadExcel}
            />
            <AssetsAccountabilityModal
                show={isAccountabilityModalOpen}
                onClose={closeAccountabilityModal}
                asset={selectedAssetForAccountability}
                users={safeUsers}
                leaderUserIds={leaderUserIds}
                onSubmit={() => {
                    // Refresh assets after accountability change
                    router.get(route('admin.assets.index'), {}, { preserveState: true, preserveScroll: true });
                }}
            />

        </SidebarLayout>
    );
}

const ACKNOWLEDGMENT_BADGES = {
    acknowledged: ['Acknowledged', 'bg-emerald-50 text-emerald-700 border-emerald-200'],
    pending: ['Pending', 'bg-amber-50 text-amber-700 border-amber-200'],
    mixed: ['Mixed', 'bg-orange-50 text-orange-700 border-orange-200'],
};

function AcknowledgmentBadge({ status }) {
    if (!status) return <span className="text-gray-400">-</span>;
    const [label, classes] = ACKNOWLEDGMENT_BADGES[status] || [status, 'bg-gray-50 text-gray-700 border-gray-200'];
    const title = status === 'mixed' ? 'Shared asset: some holders have not acknowledged yet' : undefined;
    return <span title={title} className={`px-2.5 py-1 inline-flex text-[10px] font-black uppercase tracking-widest rounded-full border ${classes}`}>{label}</span>;
}

/** Offboarding flags on the Assigned Personnel cell. */
function ClearanceBadges({ asset }) {
    const disabled = asset?.disabled_holders || [];
    if (disabled.length === 0 && !asset?.needs_new_leader) return null;
    return (
        <div className="mt-1 flex flex-wrap gap-1">
            {disabled.length > 0 && (
                <span title={`Disabled: ${disabled.join(', ')}`} className="px-2 py-0.5 inline-flex text-[10px] font-black uppercase tracking-widest rounded-full border bg-red-50 text-red-700 border-red-200">
                    {disabled.length === 1 ? 'Holder disabled' : `${disabled.length} holders disabled`}
                </span>
            )}
            {asset?.needs_new_leader && (
                <span className="px-2 py-0.5 inline-flex text-[10px] font-black uppercase tracking-widest rounded-full border bg-amber-50 text-amber-700 border-amber-200">Needs new leader</span>
            )}
        </div>
    );
}
