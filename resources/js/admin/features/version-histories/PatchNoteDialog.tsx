import { useEffect, useState } from 'react';
import { useForm, Controller } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { Check, ChevronsUpDown } from 'lucide-react';
import { PatchNote, Character, Equipment, SelectOption } from '@/types';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogFooter,
} from '@/components/ui/dialog';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Command,
    CommandEmpty,
    CommandGroup,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import { cn } from '@/lib/utils';

const patchNoteSchema = z.object({
    category: z.string().min(1, '구분을 선택해주세요'),
    patch_type: z.string().min(1, '패치 유형을 선택해주세요'),
    target_id: z.coerce.number().nullable(),
    weapon_type: z.string().nullable(),
    skill_type: z.string().nullable(),
    content: z.string().min(1, '내용을 입력해주세요'),
}).refine(
    // 캐릭터 없이 무기군만 고르면 그 무기군 캐릭터 전체에 적용된다. 둘 다 비우면 대상이 없다
    (data) => data.category !== '캐릭터' || !!data.target_id || !!data.weapon_type,
    { message: '캐릭터 또는 무기군을 선택해주세요', path: ['target_id'] }
);

type PatchNoteFormData = z.infer<typeof patchNoteSchema>;

const categories = ['캐릭터', '특성', '아이템', '시스템', '전술스킬', '기타'];
const patchTypes = ['버프', '너프', '조정', '리워크', '신규', '삭제'];
const weaponTypes = [
    '단검', '톤파', '활', '석궁', '글러브', '쌍검', '투척', '양손검', '도끼',
    '창', '방망이', '망치', '채찍', '암기', '레이피어', '기타', '쌍절곤',
    '권총', '돌격소총', '저격총', '카메라', 'VF의수', '아르카나',
];
const skillTypes = ['Q', 'W', 'E', 'R', 'T', '기본', '패시브'];
/** Select 는 빈 문자열 값을 쓸 수 없어서 '선택 안함'을 별도 값으로 둔다 */
const NONE = '__none__';

interface TargetComboboxProps {
    options: { value: string | number; label: string }[];
    value: number | null;
    onChange: (value: number | null) => void;
    selectedLabel?: string;
}

function TargetCombobox({ options, value, onChange, selectedLabel }: TargetComboboxProps) {
    const [open, setOpen] = useState(false);

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <Button
                    variant="outline"
                    role="combobox"
                    aria-expanded={open}
                    className="w-full justify-between font-normal"
                >
                    {selectedLabel || '선택...'}
                    <ChevronsUpDown className="ml-2 h-4 w-4 shrink-0 opacity-50" />
                </Button>
            </PopoverTrigger>
            <PopoverContent className="w-[--radix-popover-trigger-width] p-0" align="start">
                <Command>
                    <CommandInput placeholder="검색..." />
                    <CommandList>
                        <CommandEmpty>검색 결과가 없습니다.</CommandEmpty>
                        <CommandGroup>
                            {options.map((opt) => (
                                <CommandItem
                                    key={opt.value}
                                    value={opt.label}
                                    onSelect={() => {
                                        onChange(opt.value === value ? null : Number(opt.value));
                                        setOpen(false);
                                    }}
                                >
                                    <Check
                                        className={cn(
                                            "mr-2 h-4 w-4",
                                            value === opt.value ? "opacity-100" : "opacity-0"
                                        )}
                                    />
                                    {opt.label}
                                </CommandItem>
                            ))}
                        </CommandGroup>
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}

interface PatchNoteDialogProps {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    patchNote: PatchNote | null;
    onSubmit: (data: Partial<PatchNote>) => void;
    isSubmitting: boolean;
    characters: Character[];
    equipment: Equipment[];
    traits: SelectOption[];
    tacticalSkills: SelectOption[];
    /** 캐릭터별 사용 무기군 (한글). 캐릭터를 고르면 이 무기군만 선택지로 보여준다 */
    characterWeapons: Record<string, string[]>;
}

export function PatchNoteDialog({
    open,
    onOpenChange,
    patchNote,
    onSubmit,
    isSubmitting,
    characters,
    equipment,
    traits,
    tacticalSkills,
    characterWeapons,
}: PatchNoteDialogProps) {
    const {
        control,
        handleSubmit,
        watch,
        reset,
        setValue,
        getValues,
        formState: { errors },
    } = useForm<PatchNoteFormData>({
        resolver: zodResolver(patchNoteSchema),
        defaultValues: {
            category: '',
            patch_type: '',
            target_id: null,
            weapon_type: null,
            skill_type: null,
            content: '',
        },
    });

    const category = watch('category');
    const targetId = watch('target_id');

    // 캐릭터를 고르면 데이터가 있는 무기군만. 캐릭터가 없거나 데이터가 없는 신규 캐릭터면 전체
    // 수정 중인 노트의 저장된 무기는 지금 데이터에 없어도 남겨둔다 (열기만 해도 값이 지워지지 않도록)
    const characterWeaponList =
        category === '캐릭터' && targetId ? characterWeapons[String(targetId)] ?? [] : [];
    const savedWeapon =
        patchNote?.target_id === targetId && patchNote?.weapon_type ? patchNote.weapon_type : null;
    const weaponOptions = characterWeaponList.length
        ? [
              ...weaponTypes.filter((w) => characterWeaponList.includes(w) || w === savedWeapon),
              // 고정 목록에 없는 무기군(신규 무기)도 빠지지 않게 뒤에 붙인다
              ...characterWeaponList.filter((w) => !weaponTypes.includes(w)),
          ]
        : weaponTypes;
    const isWeaponGroup = category === '캐릭터' && !targetId && !!watch('weapon_type');

    // 캐릭터를 바꿔서 기존 무기가 선택지에 없으면 비운다
    useEffect(() => {
        const current = getValues('weapon_type');
        if (current && !weaponOptions.includes(current)) {
            setValue('weapon_type', null);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [targetId, category, characterWeapons]);

    useEffect(() => {
        if (patchNote) {
            reset({
                category: patchNote.category,
                patch_type: patchNote.patch_type,
                target_id: patchNote.target_id,
                weapon_type: patchNote.weapon_type,
                skill_type: patchNote.skill_type,
                content: patchNote.content,
            });
        } else {
            reset({
                category: '',
                patch_type: '',
                target_id: null,
                weapon_type: null,
                skill_type: null,
                content: '',
            });
        }
    }, [patchNote, reset, open]);

    const getTargetOptions = () => {
        switch (category) {
            case '캐릭터':
                return characters.map((c) => ({ value: c.id, label: c.name }));
            case '아이템':
                return equipment.map((e) => ({ value: e.id, label: e.name || '' }));
            case '특성':
                return traits;
            case '전술스킬':
                return tacticalSkills;
            default:
                return [];
        }
    };

    const showTargetSelect = ['캐릭터', '아이템', '특성', '전술스킬'].includes(category);
    const showWeaponType = category === '캐릭터';
    const showSkillType = category === '캐릭터';

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-2xl">
                <DialogHeader>
                    <DialogTitle>{patchNote ? '패치노트 수정' : '패치노트 추가'}</DialogTitle>
                </DialogHeader>

                <form onSubmit={handleSubmit(onSubmit)} className="space-y-4">
                    <div className="grid gap-4 md:grid-cols-2">
                        <div className="space-y-2">
                            <Label>구분 *</Label>
                            <Controller
                                name="category"
                                control={control}
                                render={({ field }) => (
                                    <Select value={field.value} onValueChange={field.onChange}>
                                        <SelectTrigger>
                                            <SelectValue placeholder="선택..." />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {categories.map((cat) => (
                                                <SelectItem key={cat} value={cat}>
                                                    {cat}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                            />
                            {errors.category && (
                                <p className="text-sm text-[hsl(var(--destructive))]">
                                    {errors.category.message}
                                </p>
                            )}
                        </div>

                        <div className="space-y-2">
                            <Label>패치 유형 *</Label>
                            <Controller
                                name="patch_type"
                                control={control}
                                render={({ field }) => (
                                    <Select value={field.value} onValueChange={field.onChange}>
                                        <SelectTrigger>
                                            <SelectValue placeholder="선택..." />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {patchTypes.map((type) => (
                                                <SelectItem key={type} value={type}>
                                                    {type}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                            />
                            {errors.patch_type && (
                                <p className="text-sm text-[hsl(var(--destructive))]">
                                    {errors.patch_type.message}
                                </p>
                            )}
                        </div>
                    </div>

                    {/* 항상 렌더링하고 visibility만 토글 → 구분 변경 시 모달 높이 고정 */}
                    <div
                        className={cn('space-y-2', !showTargetSelect && 'invisible')}
                        aria-hidden={!showTargetSelect}
                    >
                        <Label>대상</Label>
                        <Controller
                            name="target_id"
                            control={control}
                            render={({ field }) => {
                                const options = getTargetOptions();
                                const selectedOption = options.find(
                                    (opt) => opt.value === field.value
                                );
                                return (
                                    <TargetCombobox
                                        options={options}
                                        value={field.value}
                                        onChange={field.onChange}
                                        selectedLabel={selectedOption?.label}
                                    />
                                );
                            }}
                        />
                        {errors.target_id && (
                            <p className="text-sm text-[hsl(var(--destructive))]">
                                {errors.target_id.message}
                            </p>
                        )}
                    </div>

                    {/* 무기/스킬 행도 항상 렌더링하고 visibility만 토글 → 높이 고정 */}
                    <div
                        className={cn('grid gap-4 md:grid-cols-2', !showWeaponType && 'invisible')}
                        aria-hidden={!showWeaponType}
                    >
                        <div className="space-y-2">
                            <Label>무기</Label>
                            <Controller
                                name="weapon_type"
                                control={control}
                                render={({ field }) => (
                                    <Select
                                        value={field.value || ''}
                                        onValueChange={(v) => field.onChange(v === NONE ? null : v)}
                                    >
                                        <SelectTrigger>
                                            <SelectValue placeholder="선택 안함" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value={NONE}>선택 안함</SelectItem>
                                            {weaponOptions.map((weapon) => (
                                                <SelectItem key={weapon} value={weapon}>
                                                    {weapon}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                            />
                            {isWeaponGroup && (
                                <p className="text-xs text-[hsl(var(--muted-foreground))]">
                                    캐릭터를 비우면 이 무기군 캐릭터 전체에 적용됩니다
                                </p>
                            )}
                        </div>

                        <div
                            className={cn('space-y-2', !showSkillType && 'invisible')}
                            aria-hidden={!showSkillType}
                        >
                            <Label>스킬</Label>
                            <Controller
                                name="skill_type"
                                control={control}
                                render={({ field }) => (
                                    <Select
                                        value={field.value || ''}
                                        onValueChange={(v) => field.onChange(v === NONE ? null : v)}
                                    >
                                        <SelectTrigger>
                                            <SelectValue placeholder="선택 안함" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value={NONE}>선택 안함</SelectItem>
                                            {skillTypes.map((skill) => (
                                                <SelectItem key={skill} value={skill}>
                                                    {skill}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                )}
                            />
                        </div>
                    </div>

                    <div className="space-y-2">
                        <Label>패치 내용 *</Label>
                        <Controller
                            name="content"
                            control={control}
                            render={({ field }) => (
                                <Textarea rows={5} {...field} />
                            )}
                        />
                        {errors.content && (
                            <p className="text-sm text-[hsl(var(--destructive))]">
                                {errors.content.message}
                            </p>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            취소
                        </Button>
                        <Button type="submit" disabled={isSubmitting}>
                            {isSubmitting ? '저장 중...' : '저장'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
