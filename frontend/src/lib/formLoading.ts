import type { InjectionKey, Ref } from 'vue'

// provided by FormPage while the values the form shows are fetched: a Field then skeletons its control and keeps the rest
export const FORM_LOADING: InjectionKey<Readonly<Ref<boolean>>> = Symbol('form-loading')
